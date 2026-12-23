<?php

namespace BahriCanli\EYazisma\Enums;

/**
 * Harici imzacıya neyin verileceği. Çift özet alınmasını önlemek için iki kip birbirinden kesin ayrılır.
 */
enum ImzaGirdisi: string
{
    /** İmzacıya imzalanacak ham veri (DER signedAttrs) verilir; özeti imzacı alır. */
    case HamVeri = 'ham';

    /** İmzacıya signedAttrs'ın hazır özeti verilir; imzacı yeniden özet ALMAZ. */
    case Ozet = 'ozet';
}
