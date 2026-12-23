<?php

namespace BahriCanli\EYazisma\Denetim;

/**
 * Yaprak sertifikanın ne için kullanıldığı; keyUsage ve extendedKeyUsage beklentisini belirler.
 */
enum SertifikaAmaci: string
{
    /** Elektronik imza / mühür: digitalSignature ya da nonRepudiation. */
    case Imza = 'imza';

    /** Zaman damgası sunucusu: extendedKeyUsage içinde timeStamping, digitalSignature. */
    case ZamanDamgasi = 'zaman-damgasi';
}
