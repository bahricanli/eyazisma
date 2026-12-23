<?php

namespace BahriCanli\EYazisma\Tests\Unit;

use BahriCanli\EYazisma\Cades\Cades;
use BahriCanli\EYazisma\Cades\CadesImzalayici;
use BahriCanli\EYazisma\Cades\CadesProfilDenetleyici;
use BahriCanli\EYazisma\Cades\CadesProfilYukseltici;
use BahriCanli\EYazisma\Cades\Der;
use BahriCanli\EYazisma\Cades\ImzaPolitikasi;
use BahriCanli\EYazisma\Cades\Sertifika;
use BahriCanli\EYazisma\Cades\YerelAnahtarImzalayici;
use BahriCanli\EYazisma\Contracts\ZamanDamgasiSaglayici;
use BahriCanli\EYazisma\Enums\CadesProfili;
use BahriCanli\EYazisma\Enums\ImzaAlgoritmasi;
use BahriCanli\EYazisma\Exceptions\EYazismaException;
use BahriCanli\EYazisma\Tests\OpenSslImzalayici;
use BahriCanli\EYazisma\Tests\TestPki;
use BahriCanli\EYazisma\ZamanDamgasi\Rfc3161;
use BahriCanli\EYazisma\Tests\SahteHttpIstemci;
use PHPUnit\Framework\TestCase;

class CadesProfilTest extends TestCase
{
    private const ICERIK = '<PaketOzeti Id="1">özet</PaketOzeti>';

    private static TestPki $pki;

    public static function setUpBeforeClass(): void
    {
        self::$pki = new TestPki;
    }

    private function imza(string $ad = 'AYŞE YILMAZ', int $seri = 2001, ?ImzaPolitikasi $politika = null): string
    {
        [$anahtar, $pem] = self::$pki->imzaci(['commonName' => $ad, 'serialNumber' => '12345678950'], $seri);
        $sertifika = Sertifika::pemden($pem);

        return (new CadesImzalayici(new YerelAnahtarImzalayici($anahtar), $sertifika, ImzaAlgoritmasi::RsaSha256, $politika))->imzala(self::ICERIK);
    }

    private function tsa(?int &$sayac = null): ZamanDamgasiSaglayici
    {
        $pki = self::$pki;
        $sayac = 0;
        $say = function () use (&$sayac): void {
            $sayac++;
        };

        return new class($pki, $say) implements ZamanDamgasiSaglayici
        {
            public function __construct(private TestPki $pki, private \Closure $say)
            {
            }

            public function damga(string $ozet, string $algoritma = 'sha256'): string
            {
                ($this->say)();
                $istek = Der::kodla(0x30, Der::tamsayi("\x01").Rfc3161::mesajIzi(Rfc3161::ALGORITMALAR[$algoritma], $ozet).Der::tamsayi(random_bytes(8)).Der::kodla(0x01, "\xFF"));

                return Rfc3161::yanittanDamga($this->pki->damgaYaniti($istek));
            }
        };
    }

    public function test_bes_signature_is_detected_as_bes_only(): void
    {
        [$profil] = CadesProfilDenetleyici::incele($this->imza());

        $this->assertSame(CadesProfili::Bes, $profil->ulasilan());
        $this->assertSame('eksik', $profil->durum(CadesProfili::T));
        $this->assertSame('eksik', $profil->durum(CadesProfili::Epes));
    }

    public function test_epes_is_detected_when_a_policy_is_present(): void
    {
        [$profil] = CadesProfilDenetleyici::incele($this->imza(politika: new ImzaPolitikasi(ImzaPolitikasi::P4_OID, hash('sha256', 'p', true))));

        $this->assertSame(CadesProfili::Epes, $profil->ulasilan());
    }

    public function test_legacy_signature_without_signed_attributes_is_not_even_bes(): void
    {
        $eski = (new OpenSslImzalayici)->imzala(self::ICERIK);

        [$profil] = CadesProfilDenetleyici::incele($eski);

        $this->assertSame(CadesProfili::Yok, $profil->ulasilan());
        $this->assertNotEmpty($profil->bulgular);
    }

    public function test_tampered_signature_is_reported_invalid_not_bes(): void
    {
        $imza = $this->imza();
        $bozuk = substr($imza, 0, -10).str_repeat("\x01", 10);

        try {
            [$profil] = CadesProfilDenetleyici::incele($bozuk);
        } catch (EYazismaException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->assertNotSame(CadesProfili::Bes, $profil->ulasilan());
    }

    public function test_upgrade_to_t_adds_a_verified_timestamp_and_keeps_signed_data_byte_identical(): void
    {
        $bes = $this->imza();
        $t = CadesProfilYukseltici::tyeYukselt($bes, $this->tsa());

        [$profil] = CadesProfilDenetleyici::incele($t);
        $this->assertSame(CadesProfili::T, $profil->ulasilan());
        $this->assertSame(self::ICERIK, Cades::ac($t)['icerik']);

        $once = Cades::imzaciBilgileri($bes)[0];
        $sonra = Cades::imzaciBilgileri($t)[0];
        $this->assertSame($once['imzaDegeri'], $sonra['imzaDegeri'], 'İmza değeri değişmemeli.');
        $this->assertNull($once['damga']);
        $this->assertNotNull($sonra['damga']);

        $imzali = fn (string $cades) => Der::ogeler(Der::tek(Cades::yapisi($cades)['imzacilar'][0])['icerik'])[3]['ham'];
        $this->assertSame($imzali($bes), $imzali($t), 'İmzalı nitelikler bayt düzeyinde aynı kalmalı.');
    }

    public function test_repeating_the_upgrade_does_not_spend_another_timestamp(): void
    {
        $tsa = $this->tsa($sayac);
        $t = CadesProfilYukseltici::tyeYukselt($this->imza(), $tsa);
        $this->assertSame(1, $sayac);

        $tekrar = CadesProfilYukseltici::tyeYukselt($t, $tsa);

        $this->assertSame(1, $sayac, 'Doğrulanmış T varken damga istenmemeli.');
        $this->assertSame($t, $tekrar);
    }

    public function test_multiple_signers_are_each_upgraded(): void
    {
        $birlesik = Cades::birlestir($this->imza('BİRİNCİ', 2002), $this->imza('İKİNCİ', 2003));
        $tsa = $this->tsa($sayac);

        $t = CadesProfilYukseltici::tyeYukselt($birlesik, $tsa);

        $this->assertSame(2, $sayac);

        foreach (CadesProfilDenetleyici::incele($t) as $profil) {
            $this->assertSame(CadesProfili::T, $profil->ulasilan());
        }
    }

    public function test_upgrade_of_a_tampered_signature_is_refused(): void
    {
        $imza = $this->imza();
        $bozuk = substr($imza, 0, -10).str_repeat("\x01", 10);

        $this->expectException(EYazismaException::class);
        CadesProfilYukseltici::tyeYukselt($bozuk, $this->tsa());
    }

    public function test_timestamp_over_a_different_value_is_not_accepted_as_t(): void
    {
        $bes = $this->imza();
        $baska = $this->imza('BAŞKA', 2004);
        $baskaDamga = Cades::imzaciBilgileri(CadesProfilYukseltici::tyeYukselt($baska, $this->tsa()))[0]['damga'];

        // Başka imzanın damgasını bu imzaya iliştir: özet imza değeriyle uyuşmaz.
        $parca = Cades::yapisi($bes);
        $alanlar = Der::ogeler(Der::tek($parca['imzacilar'][0])['icerik']);
        $nitelik = Der::dizi(Der::oid(CadesProfilDenetleyici::OID_ZAMAN_DAMGASI), Der::kodla(0x31, $baskaDamga));
        $parca['imzacilar'][0] = Der::dizi(...[...array_column($alanlar, 'ham'), Der::kume(0xA1, [$nitelik])]);
        $sahte = Cades::kur($parca);

        [$profil] = CadesProfilDenetleyici::incele($sahte);

        $this->assertSame('gecersiz', $profil->durum(CadesProfili::T));
        $this->assertSame(CadesProfili::Bes, $profil->ulasilan(), 'Geçersiz T üst profile geçirmemeli.');

        $this->expectException(EYazismaException::class);
        CadesProfilYukseltici::tyeYukselt($sahte, $this->tsa());
    }

    public function test_timestamp_provider_returning_a_wrong_digest_is_refused(): void
    {
        $sahteTsa = new class($this->tsa()) implements ZamanDamgasiSaglayici
        {
            public function __construct(private ZamanDamgasiSaglayici $asil)
            {
            }

            public function damga(string $ozet, string $algoritma = 'sha256'): string
            {
                return $this->asil->damga(hash('sha256', 'başka veri', true), $algoritma);
            }
        };

        $this->expectException(EYazismaException::class);
        CadesProfilYukseltici::tyeYukselt($this->imza(), $sahteTsa);
    }

    public function test_archive_timestamp_attribute_is_reported_present_but_never_verified(): void
    {
        $t = CadesProfilYukseltici::tyeYukselt($this->imza(), $this->tsa());
        $parca = Cades::yapisi($t);
        $alanlar = Der::ogeler(Der::tek($parca['imzacilar'][0])['icerik']);
        $imzasizlar = array_column(Der::ogeler(array_pop($alanlar)['icerik']), 'ham');
        $imzasizlar[] = Der::dizi(Der::oid(CadesProfilDenetleyici::OID_ARSIV_V2), Der::kodla(0x31, Der::dizi()));
        $parca['imzacilar'][0] = Der::dizi(...[...array_column($alanlar, 'ham'), Der::kume(0xA1, $imzasizlar)]);

        [$profil] = CadesProfilDenetleyici::incele(Cades::kur($parca));

        $this->assertSame('mevcut', $profil->durum(CadesProfili::A));
        $this->assertNotSame(CadesProfili::A, $profil->ulasilan());
    }

    /**
     * T'li bir imzaya sertifika/iptal başvuruları ve (isteğe bağlı) değerleri ekler. Yapı TS 101 733 §6.2-6.3
     * ve Ek A.1 (EXPLICIT TAGS) uyarınca kurulur.
     */
    private function xUzun(string $t, bool $degerlerVar = true, bool $ocspBozuk = false): string
    {
        $araDer = self::pemDer(self::$pki->ara);
        $ocsp = random_bytes(40);
        $ocsp = Der::dizi(Der::oktet($ocsp));
        $ozetTanimi = ImzaAlgoritmasi::ozetTanimi('sha256');

        $sertifikaRefleri = Der::dizi(Der::dizi(Der::dizi($ozetTanimi, Der::oktet(hash('sha256', $araDer, true)))));
        $ocspKimlik = Der::dizi(Der::kodla(0xA2, Der::oktet(random_bytes(20))), Der::kodla(0x18, '20260101000000Z'));
        $ocspRef = Der::dizi($ocspKimlik, Der::dizi($ozetTanimi, Der::oktet(hash('sha256', $ocsp, true))));
        // EXPLICIT [1] > OcspListID > SEQUENCE OF OcspResponsesID
        $iptalRefleri = Der::dizi(Der::dizi(Der::kodla(0xA1, Der::dizi(Der::dizi($ocspRef)))));
        $degerler = Der::dizi(Der::kodla(0xA1, Der::dizi($ocspBozuk ? Der::dizi(Der::oktet('başka')) : $ocsp)));

        $nitelikler = [
            [CadesProfilDenetleyici::OID_SERTIFIKA_BASVURULARI, $sertifikaRefleri],
            [CadesProfilDenetleyici::OID_IPTAL_BASVURULARI, $iptalRefleri],
        ];

        if ($degerlerVar) {
            $nitelikler[] = [CadesProfilDenetleyici::OID_SERTIFIKA_DEGERLERI, Der::dizi($araDer)];
            $nitelikler[] = [CadesProfilDenetleyici::OID_IPTAL_DEGERLERI, $degerler];
        }

        $parca = Cades::yapisi($t);
        $alanlar = Der::ogeler(Der::tek($parca['imzacilar'][0])['icerik']);
        $imzasizlar = end($alanlar)['etiket'] === 0xA1 ? array_column(Der::ogeler(array_pop($alanlar)['icerik']), 'ham') : [];

        foreach ($nitelikler as [$oid, $deger]) {
            $imzasizlar[] = Der::dizi(Der::oid($oid), Der::kodla(0x31, $deger));
        }

        $parca['imzacilar'][0] = Der::dizi(...[...array_column($alanlar, 'ham'), Der::kume(0xA1, $imzasizlar)]);

        return Cades::kur($parca);
    }

    private static function pemDer(string $pem): string
    {
        return base64_decode(preg_replace('/-----[^-]+-----|\s/', '', $pem));
    }

    public function test_c_and_x_long_are_detected_only_when_references_match_the_values(): void
    {
        $t = CadesProfilYukseltici::tyeYukselt($this->imza(), $this->tsa());

        [$profil] = CadesProfilDenetleyici::incele($this->xUzun($t));

        $this->assertSame('dogrulandi', $profil->durum(CadesProfili::C), implode(' ', $profil->bulgular));
        $this->assertSame('dogrulandi', $profil->durum(CadesProfili::XUzun), implode(' ', $profil->bulgular));
        $this->assertSame('eksik', $profil->durum(CadesProfili::X), 'escTimeStamp yok: P4 tarzı X Long, X değil.');
        $this->assertSame(CadesProfili::XUzun, $profil->ulasilan());
    }

    public function test_references_without_values_stay_unverified(): void
    {
        $t = CadesProfilYukseltici::tyeYukselt($this->imza(), $this->tsa());

        [$profil] = CadesProfilDenetleyici::incele($this->xUzun($t, degerlerVar: false));

        $this->assertSame('mevcut', $profil->durum(CadesProfili::C));
        $this->assertSame('eksik', $profil->durum(CadesProfili::XUzun));
        $this->assertSame(CadesProfili::T, $profil->ulasilan());
    }

    public function test_tampered_revocation_value_breaks_c_and_x_long(): void
    {
        $t = CadesProfilYukseltici::tyeYukselt($this->imza(), $this->tsa());

        [$profil] = CadesProfilDenetleyici::incele($this->xUzun($t, ocspBozuk: true));

        $this->assertSame('gecersiz', $profil->durum(CadesProfili::C));
        $this->assertSame('gecersiz', $profil->durum(CadesProfili::XUzun));
        $this->assertSame(CadesProfili::T, $profil->ulasilan());
    }

    public function test_references_without_a_verified_timestamp_do_not_reach_c(): void
    {
        [$profil] = CadesProfilDenetleyici::incele($this->xUzun($this->imza()));

        $this->assertNotSame(CadesProfili::C, $profil->ulasilan());
        $this->assertNotSame(CadesProfili::XUzun, $profil->ulasilan());
    }

    public function test_upgrade_to_t_refuses_signers_that_carry_higher_profile_attributes_without_t(): void
    {
        $this->expectException(EYazismaException::class);
        CadesProfilYukseltici::tyeYukselt($this->xUzun($this->imza()), $this->tsa());
    }
}
