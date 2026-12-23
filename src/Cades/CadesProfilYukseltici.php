<?php

namespace BahriCanli\EYazisma\Cades;

use BahriCanli\EYazisma\Contracts\ZamanDamgasiSaglayici;
use BahriCanli\EYazisma\Exceptions\EYazismaException;
use BahriCanli\EYazisma\ZamanDamgasi\DamgaBilgisi;

/**
 * Var olan bir CAdES imzasını bir üst profile taşır. Hiçbir adım imzalı nitelikleri ya da imza değerini
 * değiştirmez (bayt düzeyinde korunur) ve hedef profil kanıtla doğrulanmadan başarı dönmez.
 *
 * Şu an desteklenen: BES/EPES -> T. C ve X Long için iptal verisi toplamak gerekir; o adım ayrı bir
 * iş paketidir ve burada bilerek yok. Hedefe ulaşılamıyorsa istisna fırlatılır, düşük profil yüksekmiş
 * gibi sunulmaz.
 */
final class CadesProfilYukseltici
{
    /**
     * Doğrulanmış imza zaman damgası (T) olmayan her imzacıya damga ekler. Zaten doğrulanmış T'si olana
     * dokunmaz ve damga istemez (tekrar çağrı damga harcamaz).
     *
     * @throws EYazismaException imza geçersizse, imzacıda bozuk/doğrulanamayan damga ya da üst profil
     *                           niteliği (C, X, X Long, A) varsa, damga özeti uyuşmuyorsa
     */
    public static function tyeYukselt(string $cades, ZamanDamgasiSaglayici $saglayici, string $algoritma = 'sha256'): string
    {
        $parca = Cades::yapisi($cades);
        $profiller = CadesProfilDenetleyici::incele($cades);

        foreach ($parca['imzacilar'] as $sira => $imzaci) {
            $profil = $profiller[$sira];

            if ($profil->durum(\BahriCanli\EYazisma\Enums\CadesProfili::Bes) !== 'dogrulandi') {
                throw new EYazismaException('İmza doğrulanmadan profil yükseltilemez ('.implode(' ', $profil->bulgular).').');
            }

            $durum = $profil->durum(\BahriCanli\EYazisma\Enums\CadesProfili::T);

            if ($durum === 'dogrulandi') {
                continue;
            }

            if ($durum !== 'eksik') {
                throw new EYazismaException('İmzacıda doğrulanamayan bir imza zaman damgası var; üzerine yenisi eklenmez.');
            }

            foreach ([CadesProfilDenetleyici::OID_SERTIFIKA_BASVURULARI, CadesProfilDenetleyici::OID_IPTAL_BASVURULARI,
                CadesProfilDenetleyici::OID_SERTIFIKA_DEGERLERI, CadesProfilDenetleyici::OID_IPTAL_DEGERLERI,
                CadesProfilDenetleyici::OID_ESC_DAMGASI, CadesProfilDenetleyici::OID_CERT_CRL_DAMGASI,
                CadesProfilDenetleyici::OID_ARSIV_V2, CadesProfilDenetleyici::OID_ARSIV_V3] as $oid) {
                if (in_array($oid, $profil->nitelikler, true)) {
                    throw new EYazismaException('İmzacıda T olmadan üst profil nitelikleri var; yapı tutarsız, damga eklenmedi.');
                }
            }

            $parca['imzacilar'][$sira] = self::damgaEkle($imzaci, $saglayici, $algoritma);
        }

        $yeni = Cades::kur($parca);

        foreach (CadesProfilDenetleyici::incele($yeni) as $profil) {
            if ($profil->durum(\BahriCanli\EYazisma\Enums\CadesProfili::T) !== 'dogrulandi') {
                throw new EYazismaException('Zaman damgası eklendi ama T profili doğrulanamadı: '.implode(' ', $profil->bulgular));
            }
        }

        return $yeni;
    }

    private static function damgaEkle(string $imzaci, ZamanDamgasiSaglayici $saglayici, string $algoritma): string
    {
        $alanlar = Der::ogeler(Der::tek($imzaci)['icerik']);
        $imzasizlar = [];

        if (end($alanlar)['etiket'] === 0xA1) {
            $imzasizlar = array_column(Der::ogeler(array_pop($alanlar)['icerik']), 'ham');
        }

        $imzaDegeri = end($alanlar)['icerik'];
        $damga = $saglayici->damga(hash($algoritma, $imzaDegeri, true), $algoritma);
        $bilgi = DamgaBilgisi::coz($damga);

        if ($bilgi->algoritma !== $algoritma || ! hash_equals(hash($algoritma, $imzaDegeri, true), $bilgi->ozet)) {
            throw new EYazismaException('Zaman damgası istenen imza değerinin özetini taşımıyor.');
        }

        $imzasizlar[] = Der::dizi(Der::oid(CadesProfilDenetleyici::OID_ZAMAN_DAMGASI), Der::kodla(0x31, $damga));

        // İmzalı nitelikler ve imza değeri ham baytlarıyla aynen kalır; yalnız imzasız küme genişler.
        return Der::dizi(...[...array_column($alanlar, 'ham'), Der::kume(0xA1, $imzasizlar)]);
    }
}
