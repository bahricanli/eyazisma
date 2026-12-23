<?php

namespace BahriCanli\EYazisma\Cades;

use BahriCanli\EYazisma\Contracts\HariciImzalayici;
use BahriCanli\EYazisma\Contracts\Imzalayici;
use BahriCanli\EYazisma\Contracts\ZamanDamgasiSaglayici;
use BahriCanli\EYazisma\Denetim\SertifikaDenetleyici;
use BahriCanli\EYazisma\Enums\ArsivZamanDamgasiSurumu;
use BahriCanli\EYazisma\Enums\ImzaAlgoritmasi;
use BahriCanli\EYazisma\Enums\ImzaGirdisi;

/**
 * Mevcut `Imzalayici` sözleşmesini (içerik ver, tümleşik CAdES DER al) yeni CAdES üreticisine ve bir
 * `HariciImzalayici`ya bağlar. `Paket::imzala()` ve `Paket::muhurle()` böylece değişmeden kullanılır.
 *
 * Üretilen imza CAdES-BES / EPES'tir; bir `ZamanDamgasiSaglayici` verilirse CAdES-T'ye, ayrıca bir
 * `SertifikaDenetleyici` (`uzunDonem`) verilirse iptal kanıtı canlı toplanıp CAdES-C + X Long'a yükseltilir
 * (EYP P4 imzası); ayrıca `arsiv` verilirse (X Long üzerine) CAdES-A'ya (EYP mührü, yalnız ATSv2) yükseltilir.
 * `Paket::profilDenetle()` eksik profili açıkça raporlar, düşük profil yüksekmiş gibi sunulmaz.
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
        private readonly ?SertifikaDenetleyici $uzunDonem = null,
        private readonly bool $eskiKanitaIzin = false,
        private readonly ?ArsivZamanDamgasiSurumu $arsiv = null,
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

        if ($this->uzunDonem !== null && $this->damga === null) {
            throw new \BahriCanli\EYazisma\Exceptions\EYazismaException('X Long için zaman damgası sağlayıcısı gerekir (önce T).');
        }

        if ($this->arsiv !== null && $this->uzunDonem === null) {
            throw new \BahriCanli\EYazisma\Exceptions\EYazismaException('Arşiv damgası için X Long gerekir (uzunDonem).');
        }

        if ($this->damga === null) {
            return $cades;
        }

        $cades = CadesProfilYukseltici::tyeYukselt($cades, $this->damga);

        if ($this->uzunDonem === null) {
            return $cades;
        }

        $cades = CadesProfilYukseltici::xUzunYukselt($cades, $this->uzunDonem, $this->eskiKanitaIzin);

        return $this->arsiv === null ? $cades : CadesProfilYukseltici::arsivYukselt($cades, $this->damga, $this->arsiv, denetleyici: $this->uzunDonem);
    }
}
