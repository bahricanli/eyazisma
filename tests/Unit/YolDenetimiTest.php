<?php

namespace BahriCanli\EYazisma\Tests\Unit;

use BahriCanli\EYazisma\Cades\Der;
use BahriCanli\EYazisma\Cades\Sertifika;
use BahriCanli\EYazisma\Denetim\IptalDurumu;
use BahriCanli\EYazisma\Denetim\SertifikaAmaci;
use BahriCanli\EYazisma\Denetim\SertifikaDenetimPolitikasi;
use BahriCanli\EYazisma\Denetim\SertifikaDenetleyici;
use BahriCanli\EYazisma\Tests\SahteHttpIstemci;
use BahriCanli\EYazisma\Tests\TestPki;
use PHPUnit\Framework\TestCase;

/**
 * WP4: zincir yolu kuralları (basicConstraints, keyUsage, kritik uzantılar) ve ara sertifika iptali.
 */
class YolDenetimiTest extends TestCase
{
    private static ?TestPki $pki = null;

    protected function setUp(): void
    {
        self::$pki ??= new TestPki;
    }

    /**
     * @param  array<string, mixed>  $ek  ek ya da ezilen yanıtlar
     */
    private function http(array $ek = []): SahteHttpIstemci
    {
        $pki = self::$pki;

        return new SahteHttpIstemci($ek + [
            'http://ocsp.test/' => fn (string $istek) => $pki->ocspYaniti($istek),
            'http://crl.test/' => $pki->crl([]),
            'http://crlkok.test/' => $pki->crl([], kokAdina: true),
            'http://depo.test/ara.crt' => $pki->ara,
        ]);
    }

    private function denetle(string $pem, ?SahteHttpIstemci $http = null, array $ara = [], SertifikaAmaci $amac = SertifikaAmaci::Imza, ?SertifikaDenetimPolitikasi $politika = null): \BahriCanli\EYazisma\Denetim\SertifikaDenetimi
    {
        return (new SertifikaDenetleyici([self::$pki->kok], $http ?? $this->http(), $politika))
            ->denetle(Sertifika::pemden($pem), array_map(fn (string $p) => Sertifika::pemden($p), $ara), null, $amac);
    }

    public function test_clean_chain_is_valid_and_reports_intermediate_revocation_status(): void
    {
        [, $pem] = self::$pki->imzaci(['commonName' => 'TEMİZ'], 2001);

        $sonuc = $this->denetle($pem);

        $this->assertSame('gecerli', $sonuc->sonuc(), implode(' ', $sonuc->hatalar));
        $this->assertCount(1, $sonuc->halkaIptal);
        $this->assertSame(IptalDurumu::Gecerli, $sonuc->halkaIptal[0]['iptal']);
        $this->assertSame('crl', $sonuc->halkaIptal[0]['kaynak']);
    }

    public function test_revoked_intermediate_invalidates_the_chain(): void
    {
        [, $pem] = self::$pki->imzaci(['commonName' => 'ARA İPTAL'], 2002);
        $http = $this->http(['http://crlkok.test/' => self::$pki->crl([2], kokAdina: true)]);

        $sonuc = $this->denetle($pem, $http);

        $this->assertSame('gecersiz', $sonuc->sonuc());
        $this->assertTrue($sonuc->reddedilmeli());
        $this->assertFalse($sonuc->gecerli());
    }

    public function test_unreachable_intermediate_revocation_is_uncertain_not_valid(): void
    {
        [, $pem] = self::$pki->imzaci(['commonName' => 'ARA ULAŞILAMAZ'], 2003);
        $http = new SahteHttpIstemci([
            'http://ocsp.test/' => fn (string $istek) => self::$pki->ocspYaniti($istek),
            'http://depo.test/ara.crt' => self::$pki->ara,
        ]);

        $sonuc = $this->denetle($pem, $http);

        $this->assertSame('belirsiz', $sonuc->sonuc());
        $this->assertFalse($sonuc->gecerli());
        $this->assertFalse($sonuc->reddedilmeli());
    }

    public function test_intermediate_revocation_check_can_be_relaxed_by_policy(): void
    {
        [, $pem] = self::$pki->imzaci(['commonName' => 'ARA GEVŞEK'], 2004);
        $http = new SahteHttpIstemci([
            'http://ocsp.test/' => fn (string $istek) => self::$pki->ocspYaniti($istek),
            'http://depo.test/ara.crt' => self::$pki->ara,
        ]);

        $sonuc = $this->denetle($pem, $http, politika: new SertifikaDenetimPolitikasi(araIptalZorunlu: false));

        $this->assertSame('gecerli', $sonuc->sonuc());
    }

    public function test_intermediate_that_is_not_a_ca_is_rejected(): void
    {
        [$anahtar, $yayinci] = self::$pki->uret(['commonName' => 'CA DEĞİL'], self::$pki->kok, self::$pki->kokAnahtar, 'ca_degil', 20);
        [, $yaprak] = self::$pki->uret(['commonName' => 'ALT YAPRAK'], $yayinci, $anahtar, 'yaprak', 21);

        $sonuc = $this->denetle($yaprak, ara: [$yayinci]);

        $this->assertSame('gecersiz', $sonuc->sonuc());
        $this->assertStringContainsString('CA değil', implode(' ', $sonuc->hatalar));
    }

    public function test_path_length_constraint_is_enforced(): void
    {
        [$sinirliAnahtar, $sinirli] = self::$pki->uret(['commonName' => 'SINIRLI CA'], self::$pki->kok, self::$pki->kokAnahtar, 'ara_sinirli', 30);
        [$altAnahtar, $alt] = self::$pki->uret(['commonName' => 'ALT CA'], $sinirli, $sinirliAnahtar, 'ara', 31);
        [, $yaprak] = self::$pki->uret(['commonName' => 'DERİN YAPRAK'], $alt, $altAnahtar, 'yaprak', 32);

        $sonuc = $this->denetle($yaprak, ara: [$alt, $sinirli]);

        $this->assertSame('gecersiz', $sonuc->sonuc());
        $this->assertStringContainsString('pathLenConstraint', implode(' ', $sonuc->hatalar));
    }

    public function test_leaf_without_signing_key_usage_is_rejected(): void
    {
        [, $pem] = self::$pki->uret(['commonName' => 'ŞİFRELEME'], self::$pki->ara, self::$pki->araAnahtar, 'sifreleme_yaprak', 40);

        $sonuc = $this->denetle($pem);

        $this->assertSame('gecersiz', $sonuc->sonuc());
        $this->assertStringContainsString('digitalSignature', implode(' ', $sonuc->hatalar));
    }

    public function test_timestamp_purpose_requires_the_time_stamping_eku(): void
    {
        [, $imzaci] = self::$pki->imzaci(['commonName' => 'SADECE İMZA'], 41);

        $this->assertSame('gecersiz', $this->denetle($imzaci, amac: SertifikaAmaci::ZamanDamgasi)->sonuc());
        $tsa = $this->denetle(self::$pki->tsa, $this->http(), amac: SertifikaAmaci::ZamanDamgasi);
        $this->assertTrue($tsa->zincirGecerli, implode(' ', $tsa->hatalar));
        $this->assertFalse($tsa->reddedilmeli());
    }

    public function test_unknown_critical_extension_is_rejected(): void
    {
        [, $pem] = self::$pki->uret(['commonName' => 'KRİTİK'], self::$pki->ara, self::$pki->araAnahtar, 'bilinmeyen_kritik', 42);

        $sonuc = $this->denetle($pem);

        $this->assertSame('gecersiz', $sonuc->sonuc());
        $this->assertStringContainsString('1.2.3.4.5', implode(' ', $sonuc->hatalar));
    }

    public function test_unsupported_critical_extension_makes_the_result_uncertain(): void
    {
        [, $pem] = self::$pki->uret(['commonName' => 'İSİM KISITI'], self::$pki->ara, self::$pki->araAnahtar, 'isim_kisiti_kritik', 43);

        $sonuc = $this->denetle($pem);

        $this->assertSame('belirsiz', $sonuc->sonuc());
        $this->assertNotSame([], $sonuc->desteklenmeyen);
        $this->assertFalse($sonuc->gecerli());
    }

    public function test_extension_reader_reports_criticality_and_values(): void
    {
        $uzantilar = Sertifika::pemden(self::$pki->ara)->uzantiListesi();

        $this->assertTrue($uzantilar['2.5.29.19']['kritik']);
        $this->assertSame(['ca' => true, 'yolUzunlugu' => null], Sertifika::pemden(self::$pki->ara)->temelKisitlar());
        $this->assertTrue(Sertifika::pemden(self::$pki->ara)->anahtarKullanimi()[5], 'keyCertSign');
        $this->assertSame(['1.3.6.1.5.5.7.3.8'], Sertifika::pemden(self::$pki->tsa)->genisletilmisKullanim());
    }

    public function test_delta_crl_is_never_trusted_as_proof_of_validity(): void
    {
        [, $pem] = self::$pki->imzaci(['commonName' => 'DELTA'], 50);
        $delta = Der::dizi(Der::oid('2.5.29.27'), Der::kodla(0x04, Der::tamsayi("\x01")));
        $http = $this->http([
            'http://ocsp.test/' => fn () => throw new \BahriCanli\EYazisma\Exceptions\EYazismaException('ocsp kapalı'),
            'http://crl.test/' => self::$pki->crl([], uzantilar: $delta),
        ]);

        $sonuc = $this->denetle($pem, $http);

        $this->assertSame(IptalDurumu::Bilinmiyor, $sonuc->iptal);
        $this->assertSame('belirsiz', $sonuc->sonuc());
        $this->assertStringContainsString('delta CRL', implode(' ', $sonuc->hatalar));
    }

    public function test_indirect_and_partial_crls_are_not_trusted(): void
    {
        [, $pem] = self::$pki->imzaci(['commonName' => 'KISMİ'], 51);
        $kismi = Der::dizi(Der::oid('2.5.29.28'), Der::kodla(0x04, Der::dizi(Der::kodla(0x84, "\xff"))));
        $http = $this->http([
            'http://ocsp.test/' => fn () => throw new \BahriCanli\EYazisma\Exceptions\EYazismaException('ocsp kapalı'),
            'http://crl.test/' => self::$pki->crl([], uzantilar: $kismi),
        ]);

        $sonuc = $this->denetle($pem, $http);

        $this->assertSame('belirsiz', $sonuc->sonuc());
        $this->assertStringContainsString('desteklenmiyor', implode(' ', $sonuc->hatalar));
    }

    public function test_expired_crl_is_not_used(): void
    {
        [, $pem] = self::$pki->imzaci(['commonName' => 'ESKİ CRL'], 52);
        $http = $this->http([
            'http://ocsp.test/' => fn () => throw new \BahriCanli\EYazisma\Exceptions\EYazismaException('ocsp kapalı'),
            'http://crl.test/' => self::$pki->crl([], sonrakiSaniye: -7200),
        ]);

        $sonuc = $this->denetle($pem, $http);

        $this->assertSame('belirsiz', $sonuc->sonuc());
        $this->assertStringContainsString('eskimiş', implode(' ', $sonuc->hatalar));
    }
}
