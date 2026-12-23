<?php

namespace BahriCanli\EYazisma\Enums;

/**
 * Bir imzacının ulaştığı CAdES profili. Her profil ayrı ayrı, kanıta bakılarak belirlenir; nitelik varlığı tek
 * başına profil sağlamaz (örneğin imza zaman damgası özeti uyuşmuyorsa T yoktur).
 *
 * `XUzun` bu kütüphanede "uzun dönem doğrulama verisi tam" demektir: sertifika ve iptal başvuruları ile
 * değerleri vardır. escTimeStamp / certCRLTimestamp gerektirmez; Kamu SM P4 böyledir (docs/cades-standards.md §2).
 * `X` ise başvuruların zaman damgası da alınmış (CAdES-X Type 1/2) durumdur.
 */
enum CadesProfili: string
{
    case Yok = 'yok';
    case Bes = 'bes';
    case Epes = 'epes';
    case T = 't';
    case C = 'c';
    case X = 'x';
    case XUzun = 'x-uzun';
    case A = 'a';
}
