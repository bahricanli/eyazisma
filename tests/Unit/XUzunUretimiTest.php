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
use BahriCanli\EYazisma\Denetim\SertifikaDenetimPolitikasi;
use BahriCanli\EYazisma\Denetim\SertifikaDenetleyici;
use BahriCanli\EYazisma\Enums\CadesProfili;
use BahriCanli\EYazisma\Enums\ImzaAlgoritmasi;
use BahriCanli\EYazisma\Exceptions\EYazismaException;
use BahriCanli\EYazisma\Tests\SahteHttpIstemci;
use BahriCanli\EYazisma\Tests\TestPki;
use BahriCanli\EYazisma\ZamanDamgasi\Rfc3161;
use PHPUnit\Framework\TestCase;

/**
 * CAdES-C + X Long üretimi (TS 101 733 §6.2-6.3): T'li imzaya sertifika/iptal başvuruları ve değerleri eklenir.
 */
class XUzunUretimiTest extends TestCase
{
    private const ICERIK = '<PaketOzeti Id="1">özet</PaketOzeti>';

    private static TestPki $pki;

    public static function setUpBeforeClass(): void
    {
        self::$pki = new TestPki;
    }

    private function tsa(): ZamanDamgasiSaglayici
    {
        $pki = self::$pki;

        return new class($pki) implements ZamanDamgasiSaglayici
        {
            public function __construct(private TestPki $pki)
            {
            }

            public function damga(string $ozet, string $algoritma = 'sha256'): string
            {
                $istek = Der::kodla(0x30, Der::tamsayi("\x01").Rfc3161::mesajIzi(Rfc3161::ALGORITMALAR[$algoritma], $ozet).Der::tamsayi(random_bytes(8)).Der::kodla(0x01, "\xFF"));

                return Rfc3161::yanittanDamga($this->pki->damgaYaniti($istek));
            }
        };
    }

    private function tliImza(int $seri = 3001): string
    {
        [$anahtar, $pem] = self::$pki->imzaci(['commonName' => 'AYŞE YILMAZ', 'serialNumber' => '12345678950'], $seri);
        $bes = (new CadesImzalayici(new YerelAnahtarImzalayici($anahtar), Sertifika::pemden($pem), ImzaAlgoritmasi::RsaSha256))->imzala(self::ICERIK);

        return CadesProfilYukseltici::tyeYukselt($bes, $this->tsa());
    }

    private function denetleyici(array $ek = [], ?SertifikaDenetimPolitikasi $politika = null): SertifikaDenetleyici
    {
        $pki = self::$pki;

        return new SertifikaDenetleyici([$pki->kok], new SahteHttpIstemci($ek + [
            'http://ocsp.test/' => fn (string $istek) => $pki->ocspYaniti($istek),
            'http://crl.test/' => $pki->crl([]),
            'http://crlkok.test/' => $pki->crl([], kokAdina: true),
            'http://depo.test/ara.crt' => $pki->ara,
        ]), $politika);
    }

    public function test_t_signature_is_upgraded_to_a_verified_x_long(): void
    {
        $t = $this->tliImza();

        $xl = CadesProfilYukseltici::xUzunYukselt($t, $this->denetleyici(), eskiKanitaIzin: true);

        [$profil] = CadesProfilDenetleyici::incele($xl);
        $this->assertSame('dogrulandi', $profil->durum(CadesProfili::Bes), implode(' ', $profil->bulgular));
        $this->assertSame('dogrulandi', $profil->durum(CadesProfili::T));
        $this->assertSame('dogrulandi', $profil->durum(CadesProfili::C), implode(' ', $profil->bulgular));
        $this->assertSame('dogrulandi', $profil->durum(CadesProfili::XUzun), implode(' ', $profil->bulgular));
        $this->assertSame(CadesProfili::XUzun, $profil->ulasilan());
        $this->assertNotContains(CadesProfilDenetleyici::OID_ESC_DAMGASI, $profil->nitelikler);
        $this->assertNotContains(CadesProfilDenetleyici::OID_ARSIV_V2, $profil->nitelikler);
    }

    public function test_signed_attributes_and_signature_value_stay_byte_identical(): void
    {
        $t = $this->tliImza();
        $xl = CadesProfilYukseltici::xUzunYukselt($t, $this->denetleyici(), eskiKanitaIzin: true);

        $once = Der::ogeler(Der::tek(Cades::yapisi($t)['imzacilar'][0])['icerik']);
        $sonra = Der::ogeler(Der::tek(Cades::yapisi($xl)['imzacilar'][0])['icerik']);

        // imzacı alanlarının sonuncusu (imzasız nitelikler) hariç hepsi aynen kalır
        $this->assertSame(
            array_column(array_slice($once, 0, -1), 'ham'),
            array_column(array_slice($sonra, 0, -1), 'ham'),
        );
    }

    public function test_every_chain_member_gets_reference_value_and_revocation_evidence(): void
    {
        $xl = CadesProfilYukseltici::xUzunYukselt($this->tliImza(), $this->denetleyici(), eskiKanitaIzin: true);
        $imzaci = Der::ogeler(Der::tek(Cades::yapisi($xl)['imzacilar'][0])['icerik']);
        $imzasiz = Der::ogeler(end($imzaci)['icerik']);
        $nitelikler = [];

        foreach ($imzasiz as $nitelik) {
            $parcalar = Der::ogeler($nitelik['icerik']);
            $nitelikler[Der::oidCoz($parcalar[0]['ham'])] = Der::ogeler($parcalar[1]['icerik']);
        }

        // ara + kök
        $this->assertCount(2, Der::ogeler($nitelikler[CadesProfilDenetleyici::OID_SERTIFIKA_BASVURULARI][0]['icerik']));
        $this->assertCount(2, Der::ogeler($nitelikler[CadesProfilDenetleyici::OID_SERTIFIKA_DEGERLERI][0]['icerik']));
        // imzacı (OCSP) + ara (CRL): iki CrlOcspRef
        $this->assertCount(2, Der::ogeler($nitelikler[CadesProfilDenetleyici::OID_IPTAL_BASVURULARI][0]['icerik']));
    }

    public function test_stale_revocation_evidence_is_refused_by_default(): void
    {
        // ara sertifika CRL'si thisUpdate = şimdi-60 sn: damgadan eski
        $this->expectException(EYazismaException::class);
        $this->expectExceptionMessage('eski');

        CadesProfilYukseltici::xUzunYukselt($this->tliImza(), $this->denetleyici());
    }

    public function test_signature_without_a_verified_timestamp_is_refused(): void
    {
        [$anahtar, $pem] = self::$pki->imzaci(['commonName' => 'BES'], 3002);
        $bes = (new CadesImzalayici(new YerelAnahtarImzalayici($anahtar), Sertifika::pemden($pem), ImzaAlgoritmasi::RsaSha256))->imzala(self::ICERIK);

        $this->expectException(EYazismaException::class);
        $this->expectExceptionMessage('T');

        CadesProfilYukseltici::xUzunYukselt($bes, $this->denetleyici(), eskiKanitaIzin: true);
    }

    public function test_revoked_signer_certificate_is_refused(): void
    {
        $pki = self::$pki;
        $t = $this->tliImza(3003);
        $http = ['http://ocsp.test/' => fn (string $istek) => $pki->ocspYaniti($istek, new \DateTimeImmutable('-1 hour'))];

        $this->expectException(EYazismaException::class);

        CadesProfilYukseltici::xUzunYukselt($t, $this->denetleyici($http), eskiKanitaIzin: true);
    }

    public function test_relaxed_intermediate_revocation_policy_is_refused(): void
    {
        $this->expectException(EYazismaException::class);
        $this->expectExceptionMessage('ara sertifika');

        CadesProfilYukseltici::xUzunYukselt($this->tliImza(3004), $this->denetleyici([], new SertifikaDenetimPolitikasi(araIptalZorunlu: false)), eskiKanitaIzin: true);
    }

    public function test_unreachable_revocation_source_leaves_no_x_long(): void
    {
        $t = $this->tliImza(3005);

        try {
            CadesProfilYukseltici::xUzunYukselt($t, $this->denetleyici(['http://ocsp.test/' => fn () => throw new EYazismaException('erişilemiyor'), 'http://crl.test/' => fn () => throw new EYazismaException('erişilemiyor')]), eskiKanitaIzin: true);
            $this->fail('İptal kanıtı olmadan X Long üretilmemeli.');
        } catch (EYazismaException) {
            [$profil] = CadesProfilDenetleyici::incele($t);
            $this->assertNotSame('dogrulandi', $profil->durum(CadesProfili::XUzun));
        }
    }

    public function test_already_verified_x_long_is_left_untouched(): void
    {
        $xl = CadesProfilYukseltici::xUzunYukselt($this->tliImza(3006), $this->denetleyici(), eskiKanitaIzin: true);

        $this->assertSame($xl, CadesProfilYukseltici::xUzunYukselt($xl, $this->denetleyici(), eskiKanitaIzin: true));
    }

    public function test_partial_c_attributes_are_not_extended(): void
    {
        $t = $this->tliImza(3007);
        $parca = Cades::yapisi($t);
        $alanlar = Der::ogeler(Der::tek($parca['imzacilar'][0])['icerik']);
        $imzasizlar = array_column(Der::ogeler(array_pop($alanlar)['icerik']), 'ham');
        $imzasizlar[] = Der::dizi(Der::oid(CadesProfilDenetleyici::OID_SERTIFIKA_BASVURULARI), Der::kodla(0x31, Der::dizi()));
        $parca['imzacilar'][0] = Der::dizi(...[...array_column($alanlar, 'ham'), Der::kume(0xA1, $imzasizlar)]);

        $this->expectException(EYazismaException::class);
        $this->expectExceptionMessage('kısmi');

        CadesProfilYukseltici::xUzunYukselt(Cades::kur($parca), $this->denetleyici(), eskiKanitaIzin: true);
    }

    public function test_signer_adapter_builds_x_long_when_given_timestamp_and_checker(): void
    {
        [$anahtar, $pem] = self::$pki->imzaci(['commonName' => 'ADAPTÖR'], 3008);
        $imzalayici = new CadesImzalayici(new YerelAnahtarImzalayici($anahtar), Sertifika::pemden($pem), ImzaAlgoritmasi::RsaSha256, damga: $this->tsa(), uzunDonem: $this->denetleyici(), eskiKanitaIzin: true);

        [$profil] = CadesProfilDenetleyici::incele($imzalayici->imzala(self::ICERIK));

        $this->assertSame(CadesProfili::XUzun, $profil->ulasilan());
    }

    public function test_adapter_refuses_x_long_without_a_timestamp_provider(): void
    {
        [$anahtar, $pem] = self::$pki->imzaci(['commonName' => 'ADAPTÖR'], 3009);
        $imzalayici = new CadesImzalayici(new YerelAnahtarImzalayici($anahtar), Sertifika::pemden($pem), ImzaAlgoritmasi::RsaSha256, uzunDonem: $this->denetleyici());

        $this->expectException(EYazismaException::class);

        $imzalayici->imzala(self::ICERIK);
    }
}
