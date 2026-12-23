<?php

namespace BahriCanli\EYazisma\Cades;

use BahriCanli\EYazisma\Contracts\HariciImzalayici;
use BahriCanli\EYazisma\Enums\ImzaAlgoritmasi;
use BahriCanli\EYazisma\Enums\ImzaGirdisi;
use BahriCanli\EYazisma\Exceptions\EYazismaException;
use OpenSSLAsymmetricKey;

/**
 * Bellekteki bir PEM özel anahtarıyla OpenSSL üzerinden imzalar. Yazılım anahtarları ve testler içindir;
 * üretimde anahtarın HSM ya da akıllı kartta kalması beklenir (`HariciImzalayici`).
 *
 * Anahtar hiçbir yere yazılmaz, günlüğe girmez; nesne serileştirilemez ve hata ayıklama çıktısı boştur.
 *
 * Sınırlar (PHP openssl): RSA-PSS imzalanamaz. Özet kipi (`ImzaGirdisi::Ozet`) yalnız RSA PKCS#1 v1.5 için
 * desteklenir; ECDSA özet kipi PHP ile üretilemez.
 */
final class YerelAnahtarImzalayici implements HariciImzalayici
{
    private OpenSSLAsymmetricKey $anahtar;

    public function __construct(string|OpenSSLAsymmetricKey $anahtar, ?string $parola = null)
    {
        $okunan = $anahtar instanceof OpenSSLAsymmetricKey ? $anahtar : openssl_pkey_get_private($anahtar, $parola ?? '');

        if ($okunan === false) {
            throw new EYazismaException('Özel anahtar okunamadı.');
        }

        $this->anahtar = $okunan;
    }

    public function imzala(CadesHazirlik $hazirlik): string
    {
        $tur = $hazirlik->algoritma->tur();

        if ($tur === 'pss') {
            throw new EYazismaException('Yerel anahtar RSA-PSS ile imzalayamaz (PHP openssl kısıtı); harici bir imzalayıcı kullanın.');
        }

        if ($hazirlik->girdi === ImzaGirdisi::HamVeri) {
            if (! openssl_sign($hazirlik->imzalanacakVeri(), $imza, $this->anahtar, $hazirlik->algoritma->ozet())) {
                throw new EYazismaException('İmza üretilemedi.');
            }

            return $imza;
        }

        if ($tur !== 'rsa') {
            throw new EYazismaException('Yerel anahtar özet kipinde yalnız RSA PKCS#1 v1.5 imzalayabilir.');
        }

        // RSASSA-PKCS1-v1_5 (RFC 8017 §9.2): DigestInfo (özet algoritması + NULL, özet) üzerine tip 1 dolgusu.
        // Özet burada yeniden alınmaz; harici imzacının "hazır özet" kipinin yerel karşılığıdır.
        $digestInfo = Der::dizi(
            Der::dizi(Der::oid(ImzaAlgoritmasi::ozetOid($hazirlik->algoritma->ozet())), Der::bos()),
            Der::oktet($hazirlik->imzalanacakOzet()),
        );

        if (! openssl_private_encrypt($digestInfo, $imza, $this->anahtar, OPENSSL_PKCS1_PADDING)) {
            throw new EYazismaException('İmza üretilemedi.');
        }

        return $imza;
    }

    public function __serialize(): array
    {
        throw new \LogicException('Özel anahtar taşıyan nesne serileştirilemez.');
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [];
    }
}
