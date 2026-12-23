<?php

namespace BahriCanli\EYazisma\Enums;

/**
 * CAdES-A arşiv zaman damgasının biçimi. Bilerek varsayılanı yoktur: çağıran seçmelidir.
 *
 * - `AtsV2` (`id-aa-ets-archiveTimestampV2`): EYP mühürlerinde gözlenen biçim. ETSI EN 319 122-1 yeni üretim için
 *   ATSv3'ü önerir ve ATSv2'yi kullanımdan kaldırılmış sayar; ATSv2 burada yalnız EYP uyumu için üretilir.
 * - `AtsV3` (`ats-hash-index-v3`, ATSHashIndex): bu sürümde ÜRETİLMEZ. Gerçek örnek ve Kamu SM P4 uyumu
 *   doğrulanmadan açılmayacaktır (docs/cades-standards.md).
 */
enum ArsivZamanDamgasiSurumu: string
{
    case AtsV2 = 'atsv2';
    case AtsV3 = 'atsv3';
}
