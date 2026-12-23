<?php

namespace BahriCanli\EYazisma\Cades;

use BahriCanli\EYazisma\Exceptions\EYazismaException;

/**
 * EPES için SignaturePolicyId: politikanın OID'i, özeti ve isteğe bağlı adresi.
 *
 * Politika özeti kütüphanede **gömülü değildir**: resmî özet değeri alınabilir bir kaynaktan doğrulanıp
 * çağıran tarafından verilmelidir (bkz. docs/cades-standards.md, engel 1). Özetin uzunluğu algoritmaya
 * uymuyorsa nesne oluşturulamaz.
 */
final class ImzaPolitikasi
{
    /** Kamu SM "Uzun Dönemli ve ÇİSDuP Kontrollü Güvenli Elektronik İmza Politikası (Profil P4)", sürüm 1.0. */
    public const P4_OID = '2.16.792.1.61.0.1.5070.3.3.1';

    /**
     * @param  string  $ozet  politika belgesinin ham (ikili) özeti
     */
    public function __construct(
        public readonly string $oid,
        public readonly string $ozet,
        public readonly string $ozetAlgoritmasi = 'sha256',
        public readonly ?string $uri = null,
    ) {
        if (! preg_match('/^[0-2](\.(0|[1-9][0-9]*))+$/', $oid)) {
            throw new EYazismaException('İmza politikası OID\'i geçersiz.');
        }

        if (! in_array($ozetAlgoritmasi, ['sha256', 'sha384', 'sha512'], true)) {
            throw new EYazismaException('Politika özeti için desteklenmeyen algoritma: '.$ozetAlgoritmasi);
        }

        if (strlen($ozet) !== strlen(hash($ozetAlgoritmasi, '', true))) {
            throw new EYazismaException('Politika özetinin uzunluğu algoritmayla uyuşmuyor.');
        }

        if ($uri !== null && ! preg_match('/^[\x20-\x7E]+$/', $uri)) {
            throw new EYazismaException('Politika adresi yalnız ASCII karakter içerebilir.');
        }
    }

    /**
     * SignaturePolicyId (RFC 5126 §5.8.1) kodlaması.
     */
    public function der(): string
    {
        $parcalar = [
            Der::oid($this->oid),
            Der::dizi(\BahriCanli\EYazisma\Enums\ImzaAlgoritmasi::ozetTanimi($this->ozetAlgoritmasi), Der::oktet($this->ozet)),
        ];

        if ($this->uri !== null) {
            // SigPolicyQualifierInfo: id-spq-ets-uri, IA5String
            $parcalar[] = Der::dizi(Der::dizi(Der::oid('1.2.840.113549.1.9.16.5.1'), Der::kodla(0x16, $this->uri)));
        }

        return Der::dizi(...$parcalar);
    }
}
