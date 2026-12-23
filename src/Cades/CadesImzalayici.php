<?php

namespace BahriCanli\EYazisma\Cades;

use BahriCanli\EYazisma\Contracts\HariciImzalayici;
use BahriCanli\EYazisma\Contracts\Imzalayici;
use BahriCanli\EYazisma\Contracts\ZamanDamgasiSaglayici;
use BahriCanli\EYazisma\Enums\ImzaAlgoritmasi;
use BahriCanli\EYazisma\Enums\ImzaGirdisi;

/**
 * Mevcut `Imzalayici` sözleşmesini (içerik ver, tümleşik CAdES DER al) yeni CAdES üreticisine ve bir
 * `HariciImzalayici`ya bağlar. `Paket::imzala()` ve `Paket::muhurle()` böylece değişmeden kullanılır.
 *
 * Üretilen imza CAdES-BES / EPES'tir; bir `ZamanDamgasiSaglayici` verilirse CAdES-T'ye yükseltilir.
 * EYP'nin istediği P4 (X Long) ve mühür için CAdES-A bu sınıfın kapsamı dışındadır (iptal verisi ve
 * arşiv damgası gerekir); `Paket::profilDenetle()` bu eksiği açıkça raporlar, düşük profil yüksekmiş gibi sunulmaz.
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
        private readonly ?ZamanDamgasiSaglayici $damga = null,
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

        $cades = CadesOlusturucu::tamamla($hazirlik, $this->imzalayici->imzala($hazirlik));

        return $this->damga === null ? $cades : CadesProfilYukseltici::tyeYukselt($cades, $this->damga);
    }
}
