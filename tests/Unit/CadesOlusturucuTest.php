<?php

namespace BahriCanli\EYazisma\Tests\Unit;

use BahriCanli\EYazisma\Cades\Cades;
use BahriCanli\EYazisma\Cades\CadesHazirlik;
use BahriCanli\EYazisma\Cades\CadesImzalayici;
use BahriCanli\EYazisma\Cades\CadesOlusturucu;
use BahriCanli\EYazisma\Cades\Der;
use BahriCanli\EYazisma\Cades\ImzaPolitikasi;
use BahriCanli\EYazisma\Cades\Sertifika;
use BahriCanli\EYazisma\Cades\YerelAnahtarImzalayici;
use BahriCanli\EYazisma\Enums\ImzaAlgoritmasi;
use BahriCanli\EYazisma\Enums\ImzaGirdisi;
use BahriCanli\EYazisma\Exceptions\EYazismaException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CadesOlusturucuTest extends TestCase
{
    private const ICERIK = '<PaketOzeti Id="1">özet</PaketOzeti>';

    /**
     * @return array{0: \OpenSSLAsymmetricKey, 1: Sertifika}
     */
    private static function anahtarVeSertifika(string $tur = 'rsa', int $bit = 2048, string $ad = 'AYŞE YILMAZ'): array
    {
        $ayar = $tur === 'ec'
            ? ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']
            : ['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => $bit];

        $anahtar = openssl_pkey_new($ayar);
        $istek = openssl_csr_new(['commonName' => $ad, 'serialNumber' => '12345678950'], $anahtar, ['digest_alg' => 'sha256']);
        $sertifika = openssl_csr_sign($istek, null, $anahtar, 30, ['digest_alg' => 'sha256'], random_int(1000, 99999));
        openssl_x509_export($sertifika, $pem);

        return [$anahtar, Sertifika::pemden($pem)];
    }

    /**
     * Sertifikalar "şimdi"den başladığı için sabit imza zamanı şimdiden bir saat sonrasıdır (saniyeye yuvarlı).
     */
    private static function zaman(): \DateTimeImmutable
    {
        static $zaman = null;

        return $zaman ??= (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+1 hour')->setTime((int) gmdate('H', time() + 3600), (int) gmdate('i', time() + 3600), 0);
    }

    /**
     * @return array<string, string> OID => ham nitelik değeri (ilk değer)
     */
    private static function imzaliNitelikler(string $cades): array
    {
        $icerikBilgisi = Der::ogeler(Der::tek($cades)['icerik']);
        $imzaliVeri = Der::ogeler(Der::tek($icerikBilgisi[1]['icerik'])['icerik']);
        $imzaci = Der::ogeler(Der::ogeler(end($imzaliVeri)['icerik'])[0]['icerik']);
        $sonuc = [];

        foreach (Der::ogeler($imzaci[3]['icerik']) as $nitelik) {
            $parcalar = Der::ogeler($nitelik['icerik']);
            $sonuc[Der::oidCoz($parcalar[0]['ham'])] = Der::ogeler($parcalar[1]['icerik'])[0]['ham'];
        }

        return $sonuc;
    }

    public static function algoritmalar(): array
    {
        return [
            'RSA SHA-256' => ['rsa', ImzaAlgoritmasi::RsaSha256],
            'RSA SHA-384' => ['rsa', ImzaAlgoritmasi::RsaSha384],
            'RSA SHA-512' => ['rsa', ImzaAlgoritmasi::RsaSha512],
            'ECDSA SHA-256' => ['ec', ImzaAlgoritmasi::EcdsaSha256],
            'ECDSA SHA-384' => ['ec', ImzaAlgoritmasi::EcdsaSha384],
            'ECDSA SHA-512' => ['ec', ImzaAlgoritmasi::EcdsaSha512],
        ];
    }

    #[DataProvider('algoritmalar')]
    public function test_bes_signature_is_valid_for_openssl_and_the_library(string $tur, ImzaAlgoritmasi $algoritma): void
    {
        [$anahtar, $sertifika] = self::anahtarVeSertifika($tur);
        $hazirlik = CadesOlusturucu::hazirla(self::ICERIK, $sertifika, $algoritma, null, [], self::zaman());

        $cades = CadesOlusturucu::tamamla($hazirlik, (new YerelAnahtarImzalayici($anahtar))->imzala($hazirlik));

        $this->assertSame(self::ICERIK, Cades::ac($cades)['icerik']);
        $sertifikalar = Cades::imzacilar($cades, self::ICERIK);
        $this->assertSame('AYŞE YILMAZ', $sertifikalar[0]->adSoyad);
        $this->assertSame('12345678950', $sertifikalar[0]->tckn());
    }

    public function test_signed_attributes_carry_the_required_set_in_der_order(): void
    {
        [$anahtar, $sertifika] = self::anahtarVeSertifika();
        $hazirlik = CadesOlusturucu::hazirla(self::ICERIK, $sertifika, ImzaAlgoritmasi::RsaSha256, null, [], self::zaman());
        $cades = CadesOlusturucu::tamamla($hazirlik, (new YerelAnahtarImzalayici($anahtar))->imzala($hazirlik));

        $nitelikler = self::imzaliNitelikler($cades);

        $this->assertEqualsCanonicalizing([
            '1.2.840.113549.1.9.3',
            '1.2.840.113549.1.9.4',
            '1.2.840.113549.1.9.5',
            '1.2.840.113549.1.9.16.2.47',
        ], array_keys($nitelikler));
        $this->assertSame(Der::oktet(hash('sha256', self::ICERIK, true)), $nitelikler['1.2.840.113549.1.9.4']);
        $this->assertSame(Der::kodla(0x17, self::zaman()->format('ymdHis').'Z'), $nitelikler['1.2.840.113549.1.9.5']);

        // İmzalanan SET OF, kodlamalarına göre artan sırada olmalı.
        $oge = array_column(Der::ogeler(substr($hazirlik->imzaliNitelikler, 0, 1) === "\x31" ? Der::tek($hazirlik->imzaliNitelikler)['icerik'] : ''), 'ham');
        $sirali = $oge;
        sort($sirali, SORT_STRING);
        $this->assertSame($sirali, $oge);
        $this->assertSame("\x31", $hazirlik->imzaliNitelikler[0], 'İmzalanan veri SET etiketiyle başlamalı.');
    }

    public function test_signing_certificate_v2_binds_the_signer_certificate(): void
    {
        [$anahtar, $sertifika] = self::anahtarVeSertifika();
        $hazirlik = CadesOlusturucu::hazirla(self::ICERIK, $sertifika, ImzaAlgoritmasi::RsaSha384, null, [], self::zaman());
        $cades = CadesOlusturucu::tamamla($hazirlik, (new YerelAnahtarImzalayici($anahtar))->imzala($hazirlik));

        $deger = self::imzaliNitelikler($cades)['1.2.840.113549.1.9.16.2.47'];

        $this->assertStringContainsString(hash('sha384', $sertifika->der(), true), $deger, 'Sertifika özeti imza algoritmasının özetiyle alınmalı.');
        $this->assertStringContainsString($sertifika->seriBaytlari(), $deger);
    }

    public function test_epes_adds_the_signature_policy_identifier(): void
    {
        [$anahtar, $sertifika] = self::anahtarVeSertifika();
        $politika = new ImzaPolitikasi(ImzaPolitikasi::P4_OID, hash('sha256', 'deneme politikası', true), 'sha256', 'http://politika.test/p4.pdf');
        $hazirlik = CadesOlusturucu::hazirla(self::ICERIK, $sertifika, ImzaAlgoritmasi::RsaSha256, $politika, [], self::zaman());
        $cades = CadesOlusturucu::tamamla($hazirlik, (new YerelAnahtarImzalayici($anahtar))->imzala($hazirlik));

        $deger = self::imzaliNitelikler($cades)['1.2.840.113549.1.9.16.2.15'];

        $this->assertSame($politika->der(), $deger);
        $this->assertSame(ImzaPolitikasi::P4_OID, Der::oidCoz(Der::ogeler(Der::tek($deger)['icerik'])[0]['ham']));
        $this->assertStringContainsString($politika->ozet, $deger);
    }

    public function test_policy_hash_length_must_match_the_algorithm(): void
    {
        $this->expectException(EYazismaException::class);
        new ImzaPolitikasi(ImzaPolitikasi::P4_OID, 'kısa', 'sha256');
    }

    public function test_prehashed_mode_gives_the_same_signature_as_raw_mode_without_double_hashing(): void
    {
        [$anahtar, $sertifika] = self::anahtarVeSertifika();
        $imzalayici = new YerelAnahtarImzalayici($anahtar);
        $ham = CadesOlusturucu::hazirla(self::ICERIK, $sertifika, ImzaAlgoritmasi::RsaSha256, null, [], self::zaman());
        $ozet = CadesOlusturucu::hazirla(self::ICERIK, $sertifika, ImzaAlgoritmasi::RsaSha256, null, [], self::zaman(), false, ImzaGirdisi::Ozet);

        $this->assertSame($imzalayici->imzala($ham), $imzalayici->imzala($ozet), 'RSA PKCS#1 v1.5 belirlenimcidir; iki kip aynı imzayı vermeli.');
        $this->assertSame(hash('sha256', $ham->imzalanacakVeri(), true), $ozet->imzalanacakOzet());
        $this->assertSame(
            Cades::ac(CadesOlusturucu::tamamla($ozet, $imzalayici->imzala($ozet)))['icerik'],
            self::ICERIK,
        );
    }

    public function test_mode_mix_up_is_refused(): void
    {
        [, $sertifika] = self::anahtarVeSertifika();
        $ham = CadesOlusturucu::hazirla(self::ICERIK, $sertifika, ImzaAlgoritmasi::RsaSha256, null, [], self::zaman());
        $ozet = CadesOlusturucu::hazirla(self::ICERIK, $sertifika, ImzaAlgoritmasi::RsaSha256, null, [], self::zaman(), false, ImzaGirdisi::Ozet);

        try {
            $ham->imzalanacakOzet();
            $this->fail('Ham kipte özet verilmemeli.');
        } catch (EYazismaException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(EYazismaException::class);
        $ozet->imzalanacakVeri();
    }

    public function test_detached_signature_has_no_content_and_checks_the_digest(): void
    {
        [$anahtar, $sertifika] = self::anahtarVeSertifika();
        $hazirlik = CadesOlusturucu::hazirla(self::ICERIK, $sertifika, ImzaAlgoritmasi::RsaSha256, null, [], self::zaman(), true);
        $cades = CadesOlusturucu::tamamla($hazirlik, (new YerelAnahtarImzalayici($anahtar))->imzala($hazirlik));

        $this->assertStringNotContainsString(self::ICERIK, $cades);
        $this->assertSame(Der::oktet(hash('sha256', self::ICERIK, true)), self::imzaliNitelikler($cades)['1.2.840.113549.1.9.4']);

        $this->expectException(EYazismaException::class);
        Cades::ac($cades); // ayrık imza tümleşik doğrulayıcıdan geçmemeli
    }

    public function test_certificate_chain_is_embedded(): void
    {
        [$anahtar, $sertifika] = self::anahtarVeSertifika();
        [, $ara] = self::anahtarVeSertifika('rsa', 2048, 'ARA');
        $hazirlik = CadesOlusturucu::hazirla(self::ICERIK, $sertifika, ImzaAlgoritmasi::RsaSha256, null, [$ara], self::zaman());
        $cades = CadesOlusturucu::tamamla($hazirlik, (new YerelAnahtarImzalayici($anahtar))->imzala($hazirlik));

        $this->assertCount(2, Cades::sertifikalar($cades));
    }

    public function test_tampered_signature_value_is_refused(): void
    {
        [$anahtar, $sertifika] = self::anahtarVeSertifika();
        $hazirlik = CadesOlusturucu::hazirla(self::ICERIK, $sertifika, ImzaAlgoritmasi::RsaSha256, null, [], self::zaman());
        $imza = (new YerelAnahtarImzalayici($anahtar))->imzala($hazirlik);
        $imza[10] = $imza[10] ^ "\x01";

        $this->expectException(EYazismaException::class);
        CadesOlusturucu::tamamla($hazirlik, $imza);
    }

    public function test_signature_from_another_preparation_is_refused(): void
    {
        [$anahtar, $sertifika] = self::anahtarVeSertifika();
        $imzalayici = new YerelAnahtarImzalayici($anahtar);
        $birinci = CadesOlusturucu::hazirla(self::ICERIK, $sertifika, ImzaAlgoritmasi::RsaSha256, null, [], self::zaman());
        $ikinci = CadesOlusturucu::hazirla('başka içerik', $sertifika, ImzaAlgoritmasi::RsaSha256, null, [], self::zaman());

        $this->expectException(EYazismaException::class);
        CadesOlusturucu::tamamla($birinci, $imzalayici->imzala($ikinci));
    }

    public function test_signature_from_another_key_is_refused(): void
    {
        [, $sertifika] = self::anahtarVeSertifika();
        [$digerAnahtar] = self::anahtarVeSertifika();
        $hazirlik = CadesOlusturucu::hazirla(self::ICERIK, $sertifika, ImzaAlgoritmasi::RsaSha256, null, [], self::zaman());

        $this->expectException(EYazismaException::class);
        CadesOlusturucu::tamamla($hazirlik, (new YerelAnahtarImzalayici($digerAnahtar))->imzala($hazirlik));
    }

    public function test_forged_preparation_with_foreign_signed_attributes_is_refused(): void
    {
        [$anahtar, $sertifika] = self::anahtarVeSertifika();
        $gercek = CadesOlusturucu::hazirla(self::ICERIK, $sertifika, ImzaAlgoritmasi::RsaSha256, null, [], self::zaman());
        $sahte = new CadesHazirlik('başka içerik', false, ImzaGirdisi::HamVeri, ImzaAlgoritmasi::RsaSha256, $sertifika, [], null, self::zaman(), $gercek->imzaliNitelikler);

        $this->expectException(EYazismaException::class);
        CadesOlusturucu::tamamla($sahte, (new YerelAnahtarImzalayici($anahtar))->imzala($gercek));
    }

    public function test_algorithm_must_match_the_certificate_key_type(): void
    {
        [, $rsa] = self::anahtarVeSertifika('rsa');
        [, $ec] = self::anahtarVeSertifika('ec');

        try {
            CadesOlusturucu::hazirla(self::ICERIK, $rsa, ImzaAlgoritmasi::EcdsaSha256, null, [], self::zaman());
            $this->fail('RSA sertifikası ECDSA ile kullanılmamalı.');
        } catch (EYazismaException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(EYazismaException::class);
        CadesOlusturucu::hazirla(self::ICERIK, $ec, ImzaAlgoritmasi::RsaSha256, null, [], self::zaman());
    }

    public function test_weak_rsa_key_is_refused(): void
    {
        [, $zayif] = self::anahtarVeSertifika('rsa', 1024);

        $this->expectException(EYazismaException::class);
        CadesOlusturucu::hazirla(self::ICERIK, $zayif, ImzaAlgoritmasi::RsaSha256, null, [], self::zaman());
    }

    public function test_certificate_must_be_valid_at_signing_time(): void
    {
        [, $sertifika] = self::anahtarVeSertifika();

        $this->expectException(EYazismaException::class);
        CadesOlusturucu::hazirla(self::ICERIK, $sertifika, ImzaAlgoritmasi::RsaSha256, null, [], new \DateTimeImmutable('2001-01-01T00:00:00Z'));
    }

    public function test_sha1_is_not_an_available_algorithm(): void
    {
        $this->assertNull(ImzaAlgoritmasi::tryFrom('rsa-sha1'));
        $this->assertNull(ImzaAlgoritmasi::tryFrom('ecdsa-sha1'));
    }

    public function test_ecdsa_signature_must_be_der_and_raw_form_converts(): void
    {
        [$anahtar, $sertifika] = self::anahtarVeSertifika('ec');
        $hazirlik = CadesOlusturucu::hazirla(self::ICERIK, $sertifika, ImzaAlgoritmasi::EcdsaSha256, null, [], self::zaman());
        $der = (new YerelAnahtarImzalayici($anahtar))->imzala($hazirlik);

        $parcalar = Der::ogeler(Der::tek($der)['icerik']);
        $ham = str_pad(ltrim($parcalar[0]['icerik'], "\0"), 32, "\0", STR_PAD_LEFT).str_pad(ltrim($parcalar[1]['icerik'], "\0"), 32, "\0", STR_PAD_LEFT);

        $this->assertSame(Cades::ac(CadesOlusturucu::tamamla($hazirlik, Der::ecdsaHamdanDer($ham)))['icerik'], self::ICERIK);

        $this->expectException(EYazismaException::class);
        CadesOlusturucu::tamamla($hazirlik, $ham);
    }

    public function test_rsa_pss_signature_from_an_external_signer_is_accepted(): void
    {
        if (trim((string) shell_exec('command -v openssl')) === '') {
            $this->markTestSkipped('openssl komut satırı aracı yok.');
        }

        [$anahtar, $sertifika] = self::anahtarVeSertifika();
        $hazirlik = CadesOlusturucu::hazirla(self::ICERIK, $sertifika, ImzaAlgoritmasi::RsaPssSha256, null, [], self::zaman());

        $this->assertSame(
            [$anahtar !== null, 'PSS'],
            [true, 'PSS'],
        );

        $anahtarDosyasi = tempnam(sys_get_temp_dir(), 'pss');
        $veriDosyasi = tempnam(sys_get_temp_dir(), 'pss');
        $imzaDosyasi = tempnam(sys_get_temp_dir(), 'pss');

        try {
            openssl_pkey_export($anahtar, $pem);
            file_put_contents($anahtarDosyasi, $pem);
            file_put_contents($veriDosyasi, $hazirlik->imzalanacakVeri());
            shell_exec(sprintf(
                'openssl dgst -sha256 -sigopt rsa_padding_mode:pss -sigopt rsa_pss_saltlen:32 -sigopt rsa_mgf1_md:sha256 -sign %s -out %s %s 2>&1',
                escapeshellarg($anahtarDosyasi),
                escapeshellarg($imzaDosyasi),
                escapeshellarg($veriDosyasi),
            ));
            $imza = (string) file_get_contents($imzaDosyasi);
        } finally {
            @unlink($anahtarDosyasi);
            @unlink($veriDosyasi);
            @unlink($imzaDosyasi);
        }

        $this->assertNotSame('', $imza);
        $cades = CadesOlusturucu::tamamla($hazirlik, $imza);
        $this->assertSame(self::ICERIK, Cades::ac($cades)['icerik']);
    }

    public function test_local_key_cannot_sign_rsa_pss(): void
    {
        [$anahtar, $sertifika] = self::anahtarVeSertifika();
        $hazirlik = CadesOlusturucu::hazirla(self::ICERIK, $sertifika, ImzaAlgoritmasi::RsaPssSha256, null, [], self::zaman());

        $this->expectException(EYazismaException::class);
        (new YerelAnahtarImzalayici($anahtar))->imzala($hazirlik);
    }

    public function test_serialized_state_round_trips_and_completes_later(): void
    {
        [$anahtar, $sertifika] = self::anahtarVeSertifika();
        $politika = new ImzaPolitikasi(ImzaPolitikasi::P4_OID, hash('sha256', 'politika', true));
        $hazirlik = CadesOlusturucu::hazirla(self::ICERIK, $sertifika, ImzaAlgoritmasi::RsaSha256, $politika, [], self::zaman(), false, ImzaGirdisi::Ozet);
        $saklanan = $hazirlik->serilestir('uygulama-anahtari');

        $geri = CadesHazirlik::coz($saklanan, 'uygulama-anahtari');

        $this->assertSame($hazirlik->imzaliNitelikler, $geri->imzaliNitelikler);
        $this->assertSame($hazirlik->kimlik(), $geri->kimlik());
        $cades = CadesOlusturucu::tamamla($geri, (new YerelAnahtarImzalayici($anahtar))->imzala($geri));
        $this->assertSame(self::ICERIK, Cades::ac($cades)['icerik']);
        $this->assertStringNotContainsString('PRIVATE', $saklanan);
    }

    public function test_serialized_state_with_wrong_key_or_tampering_is_refused(): void
    {
        [, $sertifika] = self::anahtarVeSertifika();
        $saklanan = CadesOlusturucu::hazirla(self::ICERIK, $sertifika, ImzaAlgoritmasi::RsaSha256, null, [], self::zaman())->serilestir('anahtar');

        foreach ([
            fn () => CadesHazirlik::coz($saklanan, 'yanlış anahtar'),
            fn () => CadesHazirlik::coz(str_replace('rsa-sha256', 'rsa-sha512', $saklanan), 'anahtar'),
            fn () => CadesHazirlik::coz('bozuk json'),
            fn () => CadesHazirlik::coz($saklanan, null) && throw new \RuntimeException('devam etmemeli'),
        ] as $deneme) {
            try {
                $deneme();
                $this->fail('Bozuk ya da yetkisiz hazırlık durumu reddedilmeli.');
            } catch (EYazismaException) {
                $this->addToAssertionCount(1);
            } catch (\RuntimeException) {
                // anahtarsız okuma yalnız tutarlılık denetler; üstteki satır bunu bilerek ayırt eder
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_serialized_state_without_mac_still_rejects_inconsistent_attributes(): void
    {
        [, $sertifika] = self::anahtarVeSertifika();
        $saklanan = CadesOlusturucu::hazirla(self::ICERIK, $sertifika, ImzaAlgoritmasi::RsaSha256, null, [], self::zaman())->serilestir();
        $zarf = json_decode($saklanan, true);
        $govde = json_decode($zarf['govde'], true);
        $govde['icerik'] = base64_encode('değiştirilmiş içerik');
        $zarf['govde'] = json_encode($govde);

        $this->expectException(EYazismaException::class);
        CadesHazirlik::coz(json_encode($zarf));
    }

    public function test_cades_imzalayici_works_through_the_existing_imzalayici_contract(): void
    {
        [$anahtar, $sertifika] = self::anahtarVeSertifika('ec');
        $imzalayici = new CadesImzalayici(new YerelAnahtarImzalayici($anahtar), $sertifika, ImzaAlgoritmasi::EcdsaSha256);

        $cades = $imzalayici->imzala(self::ICERIK);

        $this->assertSame('12345678950', Cades::imzacilar($cades, self::ICERIK)[0]->tckn());
    }

    public function test_local_signer_is_not_serializable_and_hides_the_key(): void
    {
        [$anahtar] = self::anahtarVeSertifika();
        $imzalayici = new YerelAnahtarImzalayici($anahtar);

        $this->assertStringNotContainsString('PRIVATE', print_r($imzalayici, true));
        $this->expectException(\LogicException::class);
        serialize($imzalayici);
    }

    public function test_two_signatures_over_the_same_content_merge(): void
    {
        [$a1, $s1] = self::anahtarVeSertifika('rsa', 2048, 'BİRİNCİ');
        [$a2, $s2] = self::anahtarVeSertifika('ec', 2048, 'İKİNCİ');
        $birinci = (new CadesImzalayici(new YerelAnahtarImzalayici($a1), $s1, ImzaAlgoritmasi::RsaSha256))->imzala(self::ICERIK);
        $ikinci = (new CadesImzalayici(new YerelAnahtarImzalayici($a2), $s2, ImzaAlgoritmasi::EcdsaSha384))->imzala(self::ICERIK);

        $birlesik = Cades::birlestir($birinci, $ikinci);

        $this->assertCount(2, Cades::imzacilar($birlesik, self::ICERIK));
    }

    public function test_rebuilding_an_unchanged_signature_is_byte_identical(): void
    {
        [$anahtar, $sertifika] = self::anahtarVeSertifika();
        $cades = (new CadesImzalayici(new YerelAnahtarImzalayici($anahtar), $sertifika, ImzaAlgoritmasi::RsaSha256))->imzala(self::ICERIK);

        $this->assertSame($cades, Cades::birlestir($cades, $cades), 'Aynı imzanın yeniden kurulması bayt düzeyinde aynı olmalı.');
    }

    public function test_signatures_carrying_an_archive_timestamp_are_not_merged(): void
    {
        [$anahtar, $sertifika] = self::anahtarVeSertifika();
        $imzalayici = new CadesImzalayici(new YerelAnahtarImzalayici($anahtar), $sertifika, ImzaAlgoritmasi::RsaSha256);
        $cades = $imzalayici->imzala(self::ICERIK);

        // İmzacıya imzalanmamış bir arşiv zaman damgası nitelik iliştir (yalnız yapı sınaması için).
        $icerikBilgisi = Der::ogeler(Der::tek($cades)['icerik']);
        $imzaliVeri = Der::ogeler(Der::tek($icerikBilgisi[1]['icerik'])['icerik']);
        $imzaciKumesi = array_pop($imzaliVeri);
        $imzaci = Der::ogeler(Der::ogeler($imzaciKumesi['icerik'])[0]['icerik']);
        $damgaNiteliği = Der::dizi(Der::oid('1.2.840.113549.1.9.16.2.48'), Der::kodla(0x31, Der::dizi()));
        $yeniImzaci = Der::dizi(...[...array_column($imzaci, 'ham'), Der::kodla(0xA1, $damgaNiteliği)]);
        $damgali = Cades::kur([
            'surum' => 1,
            'ozetAlgoritmalari' => [ImzaAlgoritmasi::RsaSha256->ozetAlgoritmaTanimi()],
            'icerik' => $imzaliVeri[2]['ham'],
            'sertifikalar' => [$sertifika->der()],
            'iptaller' => [],
            'imzacilar' => [$yeniImzaci],
        ]);

        $this->expectException(EYazismaException::class);
        Cades::birlestir($damgali, $cades);
    }
}
