<?php

namespace BahriCanli\EYazisma\Cades;

use BahriCanli\EYazisma\Contracts\HariciImzalayici;
use BahriCanli\EYazisma\Contracts\Imzalayici;
use BahriCanli\EYazisma\Enums\ImzaAlgoritmasi;
use BahriCanli\EYazisma\Enums\ImzaGirdisi;

/**
 * Mevcut `Imzalayici` sözleşmesini (içerik ver, tümleşik CAdES DER al) yeni CAdES üreticisine ve bir
 * `HariciImzalayici`ya bağlar. `Paket::imzala()` ve `Paket::muhurle()` böylece değişmeden kullanılır.
 *
 * Üretilen imza CAdES-BES / EPES'tir; EYP'nin istediği P4 (X Long) ve mühür P4 (CAdES-A) için profil
 * yükseltme gerekir.
 */
final class CadesImzalayici implements Imzalayici
{
    /**
     * @param  list<Sertifika>  $zincir
     */
    public function __construct(
        private readonly HariciImzalayici $imzalayici,
        private readonly Sertifika $sertifika,
        private readonly ImzaAlgoritmasi $algoritma,
        private readonly ?ImzaPolitikasi $politika = null,
        private readonly array $zincir = [],
        private readonly ImzaGirdisi $girdi = ImzaGirdisi::HamVeri,
    ) {
    }

    public function imzala(string $icerik): string
    {
        $hazirlik = CadesOlusturucu::hazirla(
            $icerik,
            $this->sertifika,
            $this->algoritma,
            $this->politika,
            $this->zincir,
            null,
            false,
            $this->girdi,
        );

        return CadesOlusturucu::tamamla($hazirlik, $this->imzalayici->imzala($hazirlik));
    }
}
