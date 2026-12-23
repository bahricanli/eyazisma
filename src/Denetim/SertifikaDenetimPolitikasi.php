<?php

namespace BahriCanli\EYazisma\Denetim;

/**
 * Sertifika denetiminin sıkılık ayarları. Varsayılanlar katıdır; gevşetmek uygulamanın bilinçli kararıdır.
 */
final class SertifikaDenetimPolitikasi
{
    /**
     * @param  bool  $araIptalZorunlu  ara sertifikaların iptal durumu da OCSP/CRL ile denetlenir; denetlenemezse sonuç belirsizdir
     * @param  bool  $zayifImzaIzinli  MD5/SHA-1 imzalı sertifika, OCSP ve CRL kabul edilir (eski belgeler için)
     * @param  int  $saatSapmasi  saniye; thisUpdate/nextUpdate karşılaştırmasında tolerans
     * @param  int  $azamiYas  saniye; nextUpdate'i olmayan OCSP yanıtının en eski kabul edilen yaşı
     */
    public function __construct(
        public readonly bool $araIptalZorunlu = true,
        public readonly bool $zayifImzaIzinli = false,
        public readonly int $saatSapmasi = 300,
        public readonly int $azamiYas = 86400,
    ) {
    }
}
