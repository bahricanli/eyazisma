<?php

namespace BahriCanli\EYazisma\Tests\Unit;

use BahriCanli\EYazisma\Cades\Cades;
use BahriCanli\EYazisma\Cades\CadesImzalayici;
use BahriCanli\EYazisma\Cades\CadesProfilDenetleyici;
use BahriCanli\EYazisma\Cades\CadesProfilYukseltici;
use BahriCanli\EYazisma\Cades\Der;
use BahriCanli\EYazisma\Cades\Sertifika;
use BahriCanli\EYazisma\Cades\YerelAnahtarImzalayici;
use BahriCanli\EYazisma\Contracts\ZamanDamgasiSaglayici;
use BahriCanli\EYazisma\Denetim\SertifikaDenetleyici;
use BahriCanli\EYazisma\Enums\ArsivZamanDamgasiSurumu;
use BahriCanli\EYazisma\Enums\CadesProfili;
use BahriCanli\EYazisma\Enums\ImzaAlgoritmasi;
use BahriCanli\EYazisma\Exceptions\EYazismaException;
use BahriCanli\EYazisma\Tests\SahteHttpIstemci;
use BahriCanli\EYazisma\Tests\TestPki;
use BahriCanli\EYazisma\ZamanDamgasi\Rfc3161;
use PHPUnit\Framework\TestCase;

/**
 * CAdES-A üretimi (ATSv2): X Long'un üzerine arşiv zaman damgası; yenileme ve guard'lar.
 */
class ArsivUretimiTest extends TestCase
{
    private const ICERIK = '<NihaiOzet Id="1">özet</NihaiOzet>';

    private static TestPki $pki;

    public static function setUpBeforeClass(): void
    {
        self::$pki = new TestPki;
    }

    private function tsa(): ZamanDamgasiSaglayici
    {
        return new class(self::$pki) implements ZamanDamgasiSaglayici
        {
            public int $cagri = 0;

            public function __construct(private TestPki $pki)
            {
            }

            public function damga(string $ozet, string $algoritma = 'sha256'): string
            {
                $this->cagri++;
                $istek = Der::kodla(0x30, Der::tamsayi("\x01").Rfc3161::mesajIzi(Rfc3161::ALGORITMALAR[$algoritma], $ozet).Der::tamsayi(random_bytes(8)).Der::kodla(0x01, "\xFF"));

                return Rfc3161::yanittanDamga($this->pki->damgaYaniti($istek));
            }
        };
    }

    private function denetleyici(): SertifikaDenetleyici
    {
        $pki = self::$pki;

        return new SertifikaDenetleyici([$pki->kok], new SahteHttpIstemci([
            'http://ocsp.test/' => fn (string $istek) => $pki->ocspYaniti($istek),
            'http://crl.test/' => $pki->crl([]),
            'http://crlkok.test/' => $pki->crl([], kokAdina: true),
            'http://depo.test/ara.crt' => $pki->ara,
        ]));
    }

    private function xUzun(int $seri = 5001, ?ZamanDamgasiSaglayici $tsa = null): string
    {
        [$anahtar, $pem] = self::$pki->imzaci(['commonName' => 'MÜHÜR', 'serialNumber' => '1234567890'], $seri);

        return (new CadesImzalayici(new YerelAnahtarImzalayici($anahtar), Sertifika::pemden($pem), ImzaAlgoritmasi::RsaSha256, damga: $tsa ?? $this->tsa(), uzunDonem: $this->denetleyici(), eskiKanitaIzin: true))->imzala(self::ICERIK);
    }

    private function imzasizOidler(string $cades, int $sira = 0): array
    {
        $alanlar = Der::ogeler(Der::tek(Cades::yapisi($cades)['imzacilar'][$sira])['icerik']);

        return array_map(fn ($n) => Der::oidCoz(Der::ogeler($n['icerik'])[0]['ham']), Der::ogeler(end($alanlar)['icerik']));
    }

    public function test_x_long_is_upgraded_to_a_verified_archive_signature(): void
    {
        $a = CadesProfilYukseltici::arsivYukselt($this->xUzun(), $this->tsa(), ArsivZamanDamgasiSurumu::AtsV2);

        [$profil] = CadesProfilDenetleyici::incele($a);
        $this->assertSame('dogrulandi', $profil->durum(CadesProfili::A), implode(' ', $profil->bulgular));
        $this->assertSame('dogrulandi', $profil->durum(CadesProfili::XUzun));
        $this->assertSame(CadesProfili::A, $profil->ulasilan());
    }

    public function test_archive_stamp_is_last_and_earlier_attributes_keep_their_bytes_and_order(): void
    {
        $xl = $this->xUzun();
        $a = CadesProfilYukseltici::arsivYukselt($xl, $this->tsa(), ArsivZamanDamgasiSurumu::AtsV2);

        $once = Der::ogeler(Der::tek(Cades::yapisi($xl)['imzacilar'][0])['icerik']);
        $sonra = Der::ogeler(Der::tek(Cades::yapisi($a)['imzacilar'][0])['icerik']);

        $this->assertSame(array_column(array_slice($once, 0, -1), 'ham'), array_column(array_slice($sonra, 0, -1), 'ham'));
        $eski = array_column(Der::ogeler(end($once)['icerik']), 'ham');
        $yeni = array_column(Der::ogeler(end($sonra)['icerik']), 'ham');
        $this->assertSame($eski, array_slice($yeni, 0, count($eski)));
        $this->assertCount(count($eski) + 1, $yeni);
        $this->assertSame(CadesProfilDenetleyici::OID_ARSIV_V2, $this->imzasizOidler($a)[count($eski)]);
        $this->assertSame(CadesProfilDenetleyici::imzaliVeriParcalari($xl), CadesProfilDenetleyici::imzaliVeriParcalari($a));
    }

    public function test_openssl_still_accepts_the_archived_signature(): void
    {
        $a = CadesProfilYukseltici::arsivYukselt($this->xUzun(), $this->tsa(), ArsivZamanDamgasiSurumu::AtsV2);
        $dosya = tempnam(sys_get_temp_dir(), 'ats');
        $kok = tempnam(sys_get_temp_dir(), 'ats');
        $ara = tempnam(sys_get_temp_dir(), 'ats');
        file_put_contents($dosya, $a);
        file_put_contents($kok, self::$pki->kok);
        file_put_contents($ara, self::$pki->ara);

        try {
            exec(sprintf('openssl cms -verify -inform DER -in %s -CAfile %s -certfile %s -purpose any -binary 2>&1', escapeshellarg($dosya), escapeshellarg($kok), escapeshellarg($ara)), $cikti, $kod);
            $this->assertSame(0, $kod, implode("\n", $cikti));
        } finally {
            array_map('unlink', [$dosya, $kok, $ara]);
        }
    }

    public function test_verified_archive_signature_is_left_untouched_and_costs_no_stamp(): void
    {
        $a = CadesProfilYukseltici::arsivYukselt($this->xUzun(), $this->tsa(), ArsivZamanDamgasiSurumu::AtsV2);
        $tsa = $this->tsa();

        $this->assertSame($a, CadesProfilYukseltici::arsivYukselt($a, $tsa, ArsivZamanDamgasiSurumu::AtsV2));
        $this->assertSame(0, $tsa->cagri);
    }

    public function test_renewal_adds_a_second_verified_archive_stamp_over_the_first(): void
    {
        $a = CadesProfilYukseltici::arsivYukselt($this->xUzun(), $this->tsa(), ArsivZamanDamgasiSurumu::AtsV2);
        $yenilenen = CadesProfilYukseltici::arsivYukselt($a, $this->tsa(), ArsivZamanDamgasiSurumu::AtsV2, yenile: true);

        $oidler = $this->imzasizOidler($yenilenen);
        $this->assertSame(2, count(array_keys($oidler, CadesProfilDenetleyici::OID_ARSIV_V2, true)));
        [$profil] = CadesProfilDenetleyici::incele($yenilenen);
        $this->assertSame('dogrulandi', $profil->durum(CadesProfili::A), implode(' ', $profil->bulgular));
    }

    public function test_archive_digest_depends_on_the_stored_order_of_earlier_attributes(): void
    {
        $a = CadesProfilYukseltici::arsivYukselt($this->xUzun(), $this->tsa(), ArsivZamanDamgasiSurumu::AtsV2);
        $parca = Cades::yapisi($a);
        $alanlar = Der::ogeler(Der::tek($parca['imzacilar'][0])['icerik']);
        $nitelikler = array_column(Der::ogeler(array_pop($alanlar)['icerik']), 'ham');

        // damgadan önceki iki niteliğin yerini değiştir: imza ve içerik aynı, yalnız saklanan sıra farklı
        [$nitelikler[0], $nitelikler[1]] = [$nitelikler[1], $nitelikler[0]];
        $parca['imzacilar'][0] = Der::dizi(...[...array_column($alanlar, 'ham'), Der::kodla(0xA1, implode('', $nitelikler))]);
        $degisik = Cades::kur($parca);

        [$profil] = CadesProfilDenetleyici::incele($degisik);
        $this->assertSame('dogrulandi', $profil->durum(CadesProfili::Bes));
        $this->assertNotSame('dogrulandi', $profil->durum(CadesProfili::A));
    }

    public function test_changing_a_signed_data_certificate_invalidates_the_archive_stamp(): void
    {
        $a = CadesProfilYukseltici::arsivYukselt($this->xUzun(), $this->tsa(), ArsivZamanDamgasiSurumu::AtsV2);
        $parca = Cades::yapisi($a);
        $parca['sertifikalar'][] = base64_decode(preg_replace('/-----[^-]+-----|\s/', '', self::$pki->kok));
        $degisik = Cades::kur($parca);

        [$profil] = CadesProfilDenetleyici::incele($degisik);
        $this->assertNotSame('dogrulandi', $profil->durum(CadesProfili::A));
    }

    public function test_signature_without_x_long_is_refused(): void
    {
        [$anahtar, $pem] = self::$pki->imzaci(['commonName' => 'T'], 5002);
        $t = (new CadesImzalayici(new YerelAnahtarImzalayici($anahtar), Sertifika::pemden($pem), ImzaAlgoritmasi::RsaSha256, damga: $this->tsa()))->imzala(self::ICERIK);

        $this->expectException(EYazismaException::class);
        $this->expectExceptionMessage('X Long');

        CadesProfilYukseltici::arsivYukselt($t, $this->tsa(), ArsivZamanDamgasiSurumu::AtsV2);
    }

    public function test_atsv3_is_not_produced(): void
    {
        $this->expectException(EYazismaException::class);
        $this->expectExceptionMessage('ATSv3');

        CadesProfilYukseltici::arsivYukselt($this->xUzun(), $this->tsa(), ArsivZamanDamgasiSurumu::AtsV3);
    }

    public function test_weak_archive_digest_is_refused(): void
    {
        $this->expectException(EYazismaException::class);

        CadesProfilYukseltici::arsivYukselt($this->xUzun(), $this->tsa(), ArsivZamanDamgasiSurumu::AtsV2, 'sha1');
    }

    public function test_provider_returning_a_stamp_for_another_digest_is_refused(): void
    {
        $sahte = new class(self::$pki) implements ZamanDamgasiSaglayici
        {
            public function __construct(private TestPki $pki)
            {
            }

            public function damga(string $ozet, string $algoritma = 'sha256'): string
            {
                $istek = Der::kodla(0x30, Der::tamsayi("\x01").Rfc3161::mesajIzi(Rfc3161::ALGORITMALAR[$algoritma], hash($algoritma, 'baska', true)).Der::tamsayi(random_bytes(8)).Der::kodla(0x01, "\xFF"));

                return Rfc3161::yanittanDamga($this->pki->damgaYaniti($istek));
            }
        };

        $this->expectException(EYazismaException::class);
        $this->expectExceptionMessage('özet');

        CadesProfilYukseltici::arsivYukselt($this->xUzun(), $sahte, ArsivZamanDamgasiSurumu::AtsV2);
    }

    public function test_adapter_builds_a_sealed_signature_in_one_call(): void
    {
        [$anahtar, $pem] = self::$pki->imzaci(['commonName' => 'MÜHÜR'], 5003);
        $imzalayici = new CadesImzalayici(new YerelAnahtarImzalayici($anahtar), Sertifika::pemden($pem), ImzaAlgoritmasi::RsaSha256, damga: $this->tsa(), uzunDonem: $this->denetleyici(), eskiKanitaIzin: true, arsiv: ArsivZamanDamgasiSurumu::AtsV2);

        [$profil] = CadesProfilDenetleyici::incele($imzalayici->imzala(self::ICERIK));

        $this->assertSame(CadesProfili::A, $profil->ulasilan());
    }

    public function test_adapter_refuses_archive_without_x_long(): void
    {
        [$anahtar, $pem] = self::$pki->imzaci(['commonName' => 'MÜHÜR'], 5004);
        $imzalayici = new CadesImzalayici(new YerelAnahtarImzalayici($anahtar), Sertifika::pemden($pem), ImzaAlgoritmasi::RsaSha256, damga: $this->tsa(), arsiv: ArsivZamanDamgasiSurumu::AtsV2);

        $this->expectException(EYazismaException::class);

        $imzalayici->imzala(self::ICERIK);
    }
}
