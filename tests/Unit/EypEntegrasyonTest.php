<?php

namespace BahriCanli\EYazisma\Tests\Unit;

use BahriCanli\EYazisma\Cades\CadesImzalayici;
use BahriCanli\EYazisma\Cades\ImzaPolitikasi;
use BahriCanli\EYazisma\Cades\Sertifika;
use BahriCanli\EYazisma\Cades\YerelAnahtarImzalayici;
use BahriCanli\EYazisma\Contracts\ZamanDamgasiSaglayici;
use BahriCanli\EYazisma\Cades\Der;
use BahriCanli\EYazisma\Denetim\SertifikaDenetleyici;
use BahriCanli\EYazisma\Dosya;
use BahriCanli\EYazisma\Enums\DagitimTuru;
use BahriCanli\EYazisma\Enums\ImzaAlgoritmasi;
use BahriCanli\EYazisma\Laravel\EYazismaManager;
use BahriCanli\EYazisma\Model\GercekSahis;
use BahriCanli\EYazisma\Model\Imza;
use BahriCanli\EYazisma\Model\Kisi;
use BahriCanli\EYazisma\Model\KurumKurulus;
use BahriCanli\EYazisma\Model\NihaiUstveri;
use BahriCanli\EYazisma\Model\TuzelSahis;
use BahriCanli\EYazisma\Paket;
use BahriCanli\EYazisma\PaketOlusturucu;
use BahriCanli\EYazisma\Tests\OpenSslImzalayici;
use BahriCanli\EYazisma\Tests\SahteHttpIstemci;
use BahriCanli\EYazisma\Tests\SahteImzalayici;
use BahriCanli\EYazisma\Tests\TestPki;
use BahriCanli\EYazisma\ZamanDamgasi\Rfc3161;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * WP5: paket özeti/nihai özet imzalama, adaptör, yapısal ile profil denetiminin ayrımı ve Laravel ayarları.
 */
class EypEntegrasyonTest extends TestCase
{
    private static TestPki $pki;

    public static function setUpBeforeClass(): void
    {
        self::$pki = new TestPki;
    }

    private function olusturucu(): PaketOlusturucu
    {
        return Paket::yeni()
            ->konu('Şenlik daveti')
            ->olusturan(TuzelSahis::mersis('0123456789012345', 'Örnek Derneği'))
            ->dagitim(new KurumKurulus('24301050', 'Adalet Bakanlığı'))
            ->dagitim(new GercekSahis(new Kisi('Ali', 'Kaya')), DagitimTuru::Bilgi)
            ->dogrulamaAdresi('https://ornek.org.tr/dogrula')
            ->ustYazi(Dosya::icerikten('%PDF-1.4 üst yazı', 'Üst Yazı.pdf'));
    }

    private function nihaiUstveri(): NihaiUstveri
    {
        return new NihaiUstveri(new DateTimeImmutable('2026-10-08T14:00:00+03:00'), '2026/41', [
            new Imza(new GercekSahis(new Kisi('Ayşe', 'Yılmaz'), gorev: 'Yönetim Kurulu Başkanı'), amac: 'Onay'),
        ]);
    }

    private function cadesImzalayici(?ImzaPolitikasi $politika = null, ?ZamanDamgasiSaglayici $damga = null): CadesImzalayici
    {
        [$anahtar, $pem] = self::$pki->imzaci(['commonName' => 'AYŞE YILMAZ', 'serialNumber' => '12345678950'], random_int(5000, 900000));

        return new CadesImzalayici(new YerelAnahtarImzalayici($anahtar), Sertifika::pemden($pem), ImzaAlgoritmasi::RsaSha256, $politika, damga: $damga);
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

    private function bulgular(\BahriCanli\EYazisma\Dogrulama\Rapor $rapor): string
    {
        return implode("\n", array_map('strval', $rapor->bulgular));
    }

    public function test_adapter_signs_the_package_digest_and_the_final_digest_not_the_whole_file(): void
    {
        $imzalayici = $this->cadesImzalayici(new ImzaPolitikasi(ImzaPolitikasi::P4_OID, hash('sha256', 'politika', true), 'sha256'));
        $paket = $this->olusturucu()->olustur();
        $paketOzeti = $paket->paketOzeti();

        $paket->imzala($imzalayici, $this->nihaiUstveri());
        $this->assertSame($paketOzeti, \BahriCanli\EYazisma\Cades\Cades::ac($paket->imza())['icerik'], 'İmza Paket Özeti içeriğini taşımalı.');

        $paket->muhurle($imzalayici);
        $this->assertSame($paket->nihaiOzet(), \BahriCanli\EYazisma\Cades\Cades::ac($paket->muhur())['icerik'], 'Mühür Nihai Özet içeriğini taşımalı.');
        $this->assertNotSame($paketOzeti, $paket->nihaiOzet());
        $this->assertTrue(Paket::icerikten($paket->icerik())->dogrula()->gecerli());
    }

    public function test_structural_validity_is_not_profile_validity(): void
    {
        $paket = $this->olusturucu()->olustur()->imzala(new SahteImzalayici, $this->nihaiUstveri())->muhurle(new SahteImzalayici);

        $this->assertTrue($paket->dogrula()->gecerli(), 'Yapısal denetim sahte imzayı yakalamaz.');
        $profil = $paket->profilDenetle();
        $this->assertFalse($profil->gecerli());
        $this->assertStringContainsString('CAdES olarak işlenemedi', $this->bulgular($profil));
    }

    public function test_plain_cms_without_policy_or_signing_certificate_v2_fails_strict_mode(): void
    {
        $imzalayici = new OpenSslImzalayici;
        $paket = $this->olusturucu()->olustur()->imzala($imzalayici, $this->nihaiUstveri())->muhurle($imzalayici);

        $this->assertTrue($paket->dogrula()->gecerli());
        $rapor = $this->bulgular($paket->profilDenetle());

        $this->assertMatchesRegularExpression('/doğrulanamadı|signingCertificateV2|politikası P4/', $rapor, 'Niteliksiz CMS sıkı modu geçmemeli.');
        $this->assertFalse($paket->profilDenetle()->gecerli());
    }

    public function test_bes_epes_and_t_signatures_are_reported_below_x_long_and_a(): void
    {
        $politika = new ImzaPolitikasi(ImzaPolitikasi::P4_OID, hash('sha256', 'politika', true), 'sha256');
        $imzalayici = $this->cadesImzalayici($politika, $this->tsa());
        $paket = $this->olusturucu()->olustur()->imzala($imzalayici, $this->nihaiUstveri())->muhurle($imzalayici);
        $rapor = $this->bulgular($paket->profilDenetle());

        $this->assertStringNotContainsString('bayt bayt', $rapor, 'İçerik doğru imzalanmış.');
        $this->assertStringNotContainsString('politikası P4', $rapor, 'Politika P4.');
        $this->assertStringContainsString('x-uzun profiline ulaşılamadı (ulaşılan: t', $rapor);
        $this->assertStringContainsString('a profiline ulaşılamadı (ulaşılan: t', $rapor);
        $this->assertFalse($paket->profilDenetle()->gecerli(), 'T profili EYP P4 için yetmez; yüksekmiş gibi sunulmaz.');
    }

    public function test_signature_over_other_content_is_flagged_in_strict_mode(): void
    {
        $imzalayici = $this->cadesImzalayici();
        $paket = $this->olusturucu()->olustur();
        $paket->imzaEkle($imzalayici->imzala('başka içerik'), $this->nihaiUstveri())->muhurle($imzalayici);

        $this->assertStringContainsString('bayt bayt aynısını imzalamamış', $this->bulgular($paket->profilDenetle()));
    }

    public function test_strict_mode_always_states_what_it_does_not_cover(): void
    {
        $paket = $this->olusturucu()->olustur()->imzala(new SahteImzalayici, $this->nihaiUstveri())->muhurle(new SahteImzalayici);

        $this->assertStringContainsString('hukuki geçerlilik anlamına gelmez', $this->bulgular($paket->profilDenetle()));
    }

    public function test_strict_mode_is_not_applied_to_eyp_1x(): void
    {
        $paket = Paket::yeni()
            ->surum('1.3')
            ->konu('Eski')
            ->olusturan(TuzelSahis::mersis('0123456789012345', 'Örnek Derneği'))
            ->dagitim(new KurumKurulus('24301050', 'Adalet Bakanlığı'))
            ->ustYazi(Dosya::icerikten('%PDF-1.4 yazı', 'yazi.pdf'))
            ->belge(new DateTimeImmutable('2026-10-08T00:00:00+03:00'), '06-061-115-2026-22')
            ->olustur()
            ->imzala(new SahteImzalayici, new NihaiUstveri(new DateTimeImmutable('2026-10-08T00:00:00+03:00'), '06-061-115-2026-22', [
                new Imza(new GercekSahis(new Kisi('Ayşe', 'Yılmaz'), '12345678902', 'Başkan')),
            ]));

        $rapor = $paket->profilDenetle();

        $this->assertTrue($rapor->gecerli());
        $this->assertStringContainsString('1.x', $this->bulgular($rapor));
    }

    public function test_certificate_checks_run_through_the_package_api(): void
    {
        $pki = self::$pki;
        $imzalayici = $this->cadesImzalayici();
        $paket = $this->olusturucu()->olustur()->imzala($imzalayici, $this->nihaiUstveri())->muhurle($imzalayici);
        $http = new SahteHttpIstemci([
            'http://ocsp.test/' => fn (string $istek) => $pki->ocspYaniti($istek),
            'http://crlkok.test/' => $pki->crl([], kokAdina: true),
            'http://depo.test/ara.crt' => $pki->ara,
        ]);

        $sonuc = $paket->imzalariDenetle(new SertifikaDenetleyici([$pki->kok], $http));

        $this->assertCount(1, $sonuc['imza']);
        $this->assertCount(1, $sonuc['muhur']);
        $this->assertSame('gecerli', $sonuc['imza'][0]->sertifikaDenetimi->sonuc());
    }

    public function test_certificate_checks_refuse_a_signature_over_other_content(): void
    {
        $imzalayici = $this->cadesImzalayici();
        $paket = $this->olusturucu()->olustur()->imzaEkle($imzalayici->imzala('başka'), $this->nihaiUstveri());

        $this->expectException(\BahriCanli\EYazisma\Exceptions\GecersizPaketException::class);

        $paket->imzalariDenetle(new SertifikaDenetleyici([self::$pki->kok], new SahteHttpIstemci([])));
    }

    public function test_laravel_manager_builds_the_certificate_checker_from_config(): void
    {
        $dizin = sys_get_temp_dir().'/eyp-kok-'.bin2hex(random_bytes(4));
        mkdir($dizin);
        file_put_contents($dizin.'/kok.pem', self::$pki->kok);

        try {
            $yonetici = new EYazismaManager(['denetim' => ['guvenilir_koker_dizini' => $dizin, 'http' => ['azami_boyut' => 1000]]]);
            $this->assertSame(1, $yonetici->sertifikaDenetleyici()->kokSayisi());
            $this->assertSame(0, (new EYazismaManager([]))->sertifikaDenetleyici()->kokSayisi(), 'Kök verilmezse hiçbir şey güvenilir sayılmaz.');
        } finally {
            @unlink($dizin.'/kok.pem');
            @rmdir($dizin);
        }
    }

    public function test_existing_config_keys_are_still_present(): void
    {
        $config = require __DIR__.'/../../config/eyazisma.php';

        foreach (['olusturan', 'dogrulama_adresi', 'dil', 'surum', 'ozet_algoritmalari'] as $anahtar) {
            $this->assertArrayHasKey($anahtar, $config);
        }

        $this->assertArrayHasKey('denetim', $config);
        $this->assertFalse($config['denetim']['http']['ozel_adreslere_izin']);
    }

    public function test_real_eyp_package_passes_strict_mode_when_available(): void
    {
        $dosya = getenv('EYP_ORNEK_DOSYASI');

        if ($dosya === false || ! is_file($dosya)) {
            $this->markTestSkipped('EYP_ORNEK_DOSYASI (gerçek bir .eyp) verilmedi.');
        }

        $paket = Paket::ac($dosya);
        $rapor = $paket->profilDenetle();

        $this->assertSame([], array_map('strval', $rapor->hatalar()), 'Gerçek EYP 2.x paketi sıkı modda hatasız olmalı.');
    }
}
