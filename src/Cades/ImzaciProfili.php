<?php

namespace BahriCanli\EYazisma\Cades;

use BahriCanli\EYazisma\Enums\CadesProfili;

/**
 * Tek imzacının profil incelemesi. `durumlar` her profil için üç değerden birini taşır:
 * `dogrulandi` (kanıt denetlendi), `mevcut` (nitelik var ama bu kütüphane doğrulayamadı: belirsiz) ya da `eksik`.
 * `gecersiz` nitelik var ama denetimden geçmedi demektir; üst profiller o durumda da sağlanmış sayılmaz.
 *
 * @phpstan-type Durum 'dogrulandi'|'mevcut'|'eksik'|'gecersiz'
 */
final class ImzaciProfili
{
    /**
     * @param  array<string, string>  $durumlar  CadesProfili değeri => durum
     * @param  list<string>  $nitelikler  imzalı ve imzasız niteliklerin OID'leri
     * @param  list<string>  $bulgular  insan okunur açıklamalar
     */
    public function __construct(
        public readonly array $durumlar,
        public readonly array $nitelikler,
        public readonly array $bulgular,
    ) {
    }

    public function durum(CadesProfili $profil): string
    {
        return $this->durumlar[$profil->value] ?? 'eksik';
    }

    /**
     * Doğrulanmış en yüksek profil. Zincir kesilirse (ör. T geçersizse) üst profiller doğrulanmış sayılmaz.
     * Sıra: BES/EPES (imza), sonra T, C, X ya da XUzun (P4: X şart değil), en üstte A.
     */
    public function ulasilan(): CadesProfili
    {
        $tamam = fn (CadesProfili $p) => $this->durum($p) === 'dogrulandi';
        $ulasilan = CadesProfili::Yok;

        if (! $tamam(CadesProfili::Bes)) {
            return $ulasilan;
        }

        $ulasilan = $tamam(CadesProfili::Epes) ? CadesProfili::Epes : CadesProfili::Bes;

        if (! $tamam(CadesProfili::T)) {
            return $ulasilan;
        }

        $ulasilan = CadesProfili::T;

        if (! $tamam(CadesProfili::C)) {
            return $ulasilan;
        }

        $ulasilan = $tamam(CadesProfili::X) ? CadesProfili::X : CadesProfili::C;

        if ($tamam(CadesProfili::XUzun)) {
            $ulasilan = CadesProfili::XUzun;

            if ($tamam(CadesProfili::A)) {
                $ulasilan = CadesProfili::A;
            }
        }

        return $ulasilan;
    }
}
