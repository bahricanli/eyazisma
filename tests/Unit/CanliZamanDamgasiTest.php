<?php

namespace BahriCanli\EYazisma\Tests\Unit;

use BahriCanli\EYazisma\Cades\CadesImzalayici;
use BahriCanli\EYazisma\Cades\CadesProfilDenetleyici;
use BahriCanli\EYazisma\Cades\CadesProfilYukseltici;
use BahriCanli\EYazisma\Cades\Sertifika;
use BahriCanli\EYazisma\Cades\YerelAnahtarImzalayici;
use BahriCanli\EYazisma\Denetim\SertifikaDenetleyici;
use BahriCanli\EYazisma\Enums\CadesProfili;
use BahriCanli\EYazisma\Enums\ImzaAlgoritmasi;
use BahriCanli\EYazisma\Tests\TestPki;
use BahriCanli\EYazisma\ZamanDamgasi\DamgaBilgisi;
use BahriCanli\EYazisma\ZamanDamgasi\Rfc3161;
use PHPUnit\Framework\TestCase;

/**
 * GERÇEK zaman damgası sunucusuna karşı, yalnız ortam değişkenleri verilirse çalışan opt-in test.
 * Sunucuya yalnız rastgele içeriğin özeti gider; kimlik bilgileri ortamdan okunur, hiçbir yere yazılmaz.
 *
 *   EYP_TSA_URL           zaman damgası sunucusu adresi (zorunlu)
 *   EYP_TSA_KIMLIK        basic | kamusm | yok (varsayılan: yok)
 *   EYP_TSA_KULLANICI     kullanıcı adı / müşteri numarası
 *   EYP_TSA_PAROLA        parola
 *   EYP_KOK_DIZINI        güvenilir kök sertifikaların (pem/crt/cer) dizini; verilirse sunucu zinciri de denetlenir
 */
class CanliZamanDamgasiTest extends TestCase
{
    private function saglayici(): Rfc3161
    {
        $adres = getenv('EYP_TSA_URL');

        if ($adres === false || $adres === '') {
            $this->markTestSkipped('EYP_TSA_URL verilmedi; canlı zaman damgası testi atlandı.');
        }

        return new Rfc3161(
            $adres,
            getenv('EYP_TSA_KULLANICI') ?: null,
            getenv('EYP_TSA_PAROLA') ?: null,
            getenv('EYP_TSA_KIMLIK') ?: 'yok',
        );
    }

    public function test_live_server_returns_a_token_for_our_digest(): void
    {
        $ozet = hash('sha256', random_bytes(32), true);

        $bilgi = DamgaBilgisi::coz($this->saglayici()->damga($ozet));

        $this->assertSame('sha256', $bilgi->algoritma);
        $this->assertSame($ozet, $bilgi->ozet);
        $this->assertNotNull($bilgi->sunucu, 'Belirteçte damga sunucusu sertifikası yok.');
        $this->assertLessThan(300, abs(time() - $bilgi->zaman->getTimestamp()), 'Sunucu saati yerel saatten 5 dakikadan fazla sapıyor.');
    }

    public function test_live_timestamp_upgrades_a_local_signature_to_a_verified_t(): void
    {
        $pki = new TestPki;
        [$anahtar, $pem] = $pki->imzaci(['commonName' => 'CANLI TEST'], 7001);
        $t = (new CadesImzalayici(new YerelAnahtarImzalayici($anahtar), Sertifika::pemden($pem), ImzaAlgoritmasi::RsaSha256, damga: $this->saglayici()))->imzala('<PaketOzeti>canlı</PaketOzeti>');

        [$profil] = CadesProfilDenetleyici::incele($t);
        $this->assertSame('dogrulandi', $profil->durum(CadesProfili::T), implode(' ', $profil->bulgular));

        $dizin = getenv('EYP_KOK_DIZINI');

        if ($dizin === false || $dizin === '') {
            $this->markTestIncomplete('EYP_KOK_DIZINI verilmedi; sunucu zinciri denetlenmedi.');
        }

        [$zincirli] = CadesProfilDenetleyici::incele($t, SertifikaDenetleyici::dizinden($dizin));
        $this->assertContains($zincirli->durum(CadesProfili::T), ['dogrulandi', 'mevcut'], implode(' ', $zincirli->bulgular));
        fwrite(STDERR, "\nCanlı TSA zincir sonucu: ".$zincirli->durum(CadesProfili::T).' | '.implode(' ', $zincirli->bulgular)."\n");
    }
}
