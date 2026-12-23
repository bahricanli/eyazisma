<?php

namespace BahriCanli\EYazisma\Cades;

use BahriCanli\EYazisma\Enums\ImzaAlgoritmasi;
use DateTimeInterface;

/**
 * CAdES-BES / EPES için imzalı nitelikler (RFC 5652 §11, RFC 5035, RFC 5126 §5.8).
 *
 * Üretilen nitelikler: contentType, messageDigest, signingTime, signingCertificateV2 ve (varsa)
 * signaturePolicyIdentifier. İmzaya girdi olan kümeyi (DER SET OF, etiket 0x31) döndürür; SignerInfo'ya
 * konurken etiketi [0] IMPLICIT (0xA0) yapılır.
 *
 * @internal
 */
final class ImzaNitelikleri
{
    public const ICERIK_TURU = '1.2.840.113549.1.9.3';

    public const OZET = '1.2.840.113549.1.9.4';

    public const IMZA_ZAMANI = '1.2.840.113549.1.9.5';

    public const POLITIKA = '1.2.840.113549.1.9.16.2.15';

    public const IMZACI_SERTIFIKASI_V2 = '1.2.840.113549.1.9.16.2.47';

    public const VERI = '1.2.840.113549.1.7.1';

    /**
     * @return string imzalanacak DER SET OF Attribute
     */
    public static function olustur(
        string $icerikOzeti,
        Sertifika $sertifika,
        ImzaAlgoritmasi $algoritma,
        DateTimeInterface $imzaZamani,
        ?ImzaPolitikasi $politika = null,
    ): string {
        $nitelikler = [
            self::nitelik(self::ICERIK_TURU, Der::oid(self::VERI)),
            self::nitelik(self::OZET, Der::oktet($icerikOzeti)),
            self::nitelik(self::IMZA_ZAMANI, Der::zamanKodla($imzaZamani)),
            self::nitelik(self::IMZACI_SERTIFIKASI_V2, self::imzaciSertifikasiV2($sertifika, $algoritma->ozet())),
        ];

        if ($politika !== null) {
            $nitelikler[] = self::nitelik(self::POLITIKA, $politika->der());
        }

        return Der::siraliKume(0x31, $nitelikler);
    }

    /**
     * SET etiketini SignerInfo.signedAttrs için [0] IMPLICIT'e çevirir; içerik baytları aynı kalır.
     */
    public static function signerInfoIcin(string $imzaliNitelikler): string
    {
        return "\xA0".substr($imzaliNitelikler, 1);
    }

    private static function nitelik(string $oid, string $deger): string
    {
        return Der::dizi(Der::oid($oid), Der::kodla(0x31, $deger));
    }

    /**
     * SigningCertificateV2 { certs { ESSCertIDv2 } }; issuerSerial her zaman yazılır.
     */
    private static function imzaciSertifikasiV2(Sertifika $sertifika, string $ozet): string
    {
        $kimlik = [];

        if ($ozet !== 'sha256') {
            // hashAlgorithm DEFAULT sha256: varsayılan değer DER'de yazılmaz
            $kimlik[] = ImzaAlgoritmasi::ozetTanimi($ozet);
        }

        $kimlik[] = Der::oktet(hash($ozet, $sertifika->der(), true));
        $kimlik[] = Der::dizi(
            Der::dizi(Der::kodla(0xA4, $sertifika->yayinciDer())),
            Der::kodla(0x02, $sertifika->seriBaytlari()),
        );

        return Der::dizi(Der::dizi(Der::dizi(...$kimlik)));
    }
}
