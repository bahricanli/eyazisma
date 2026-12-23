<?php

namespace BahriCanli\EYazisma\Tests\Unit;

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
 * Zaman damgası sunucusu sertifikasının zinciri ve iptali profil denetimine bağlı (T ve arşiv damgası).
 */
class TsaZinciriTest extends TestCase
{
    private const ICERIK = '<PaketOzeti Id="1">özet</PaketOzeti>';

    private static TestPki $pki;

    public static function setUpBeforeClass(): void
    {
        self::$pki = new TestPki;
    }

    private function tsa(): ZamanDamgasiSaglayici
    {
        return new class(self::$pki) implements ZamanDamgasiSaglayici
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

    /**
     * @param  array<string, mixed>  $ek
     */
    private function denetleyici(array $ek = [], ?TestPki $guven = null): SertifikaDenetleyici
    {
        $pki = self::$pki;

        return new SertifikaDenetleyici([($guven ?? $pki)->kok], new SahteHttpIstemci($ek + [
            'http://ocsp.test/' => fn (string $istek) => $pki->ocspYaniti($istek),
            'http://crl.test/' => $pki->crl([]),
            'http://crlkok.test/' => $pki->crl([], kokAdina: true),
            'http://depo.test/ara.crt' => $pki->ara,
        ]));
    }

    private function tliImza(int $seri): string
    {
        [$anahtar, $pem] = self::$pki->imzaci(['commonName' => 'TSA TEST'], $seri);

        return (new CadesImzalayici(new YerelAnahtarImzalayici($anahtar), Sertifika::pemden($pem), ImzaAlgoritmasi::RsaSha256, damga: $this->tsa()))->imzala(self::ICERIK);
    }

    public function test_without_a_checker_the_server_chain_is_reported_as_not_evaluated(): void
    {
        [$profil] = CadesProfilDenetleyici::incele($this->tliImza(6001));

        $this->assertSame('dogrulandi', $profil->durum(CadesProfili::T));
        $this->assertStringContainsString('değerlendirilmedi', implode(' ', $profil->bulgular));
    }

    public function test_valid_server_chain_keeps_t_verified_and_drops_the_caveat(): void
    {
        [$profil] = CadesProfilDenetleyici::incele($this->tliImza(6002), $this->denetleyici());

        $this->assertSame('dogrulandi', $profil->durum(CadesProfili::T), implode(' ', $profil->bulgular));
        $this->assertStringNotContainsString('değerlendirilmedi', implode(' ', $profil->bulgular));
    }

    public function test_server_chain_to_an_untrusted_root_makes_t_invalid(): void
    {
        [$profil] = CadesProfilDenetleyici::incele($this->tliImza(6003), $this->denetleyici([], new TestPki));

        $this->assertSame('gecersiz', $profil->durum(CadesProfili::T));
        $this->assertNotSame(CadesProfili::T, $profil->ulasilan());
    }

    public function test_revoked_server_certificate_makes_t_invalid(): void
    {
        $iptalli = ['http://crlkok.test/' => self::$pki->crl([3], kokAdina: true)];

        [$profil] = CadesProfilDenetleyici::incele($this->tliImza(6004), $this->denetleyici($iptalli));

        $this->assertSame('gecersiz', $profil->durum(CadesProfili::T), implode(' ', $profil->bulgular));
    }

    public function test_unreachable_revocation_for_the_server_makes_t_unproven_not_valid(): void
    {
        $erisilemez = ['http://crlkok.test/' => fn () => throw new EYazismaException('erişilemiyor')];

        [$profil] = CadesProfilDenetleyici::incele($this->tliImza(6005), $this->denetleyici($erisilemez));

        $this->assertSame('mevcut', $profil->durum(CadesProfili::T), implode(' ', $profil->bulgular));
    }

    public function test_x_long_upgrade_refuses_when_the_timestamp_server_chain_cannot_be_proven(): void
    {
        $t = $this->tliImza(6006);
        $erisilemez = ['http://crlkok.test/' => fn () => throw new EYazismaException('erişilemiyor')];

        $this->expectException(EYazismaException::class);

        CadesProfilYukseltici::xUzunYukselt($t, $this->denetleyici($erisilemez), eskiKanitaIzin: true);
    }

    public function test_archive_stamp_server_chain_is_checked_too(): void
    {
        [$anahtar, $pem] = self::$pki->imzaci(['commonName' => 'MÜHÜR'], 6007);
        $a = (new CadesImzalayici(new YerelAnahtarImzalayici($anahtar), Sertifika::pemden($pem), ImzaAlgoritmasi::RsaSha256, damga: $this->tsa(), uzunDonem: $this->denetleyici(), eskiKanitaIzin: true, arsiv: ArsivZamanDamgasiSurumu::AtsV2))->imzala(self::ICERIK);

        [$iyi] = CadesProfilDenetleyici::incele($a, $this->denetleyici());
        $this->assertSame('dogrulandi', $iyi->durum(CadesProfili::A), implode(' ', $iyi->bulgular));

        [$kotu] = CadesProfilDenetleyici::incele($a, $this->denetleyici(['http://crlkok.test/' => self::$pki->crl([3], kokAdina: true)]));
        $this->assertNotSame('dogrulandi', $kotu->durum(CadesProfili::A));
    }
}
