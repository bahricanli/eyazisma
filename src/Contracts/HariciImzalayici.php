<?php

namespace BahriCanli\EYazisma\Contracts;

use BahriCanli\EYazisma\Cades\CadesHazirlik;

/**
 * İmza değerini kütüphanenin dışında üreten imzacı: HSM, akıllı kart, uzak imza hizmeti ya da mobil imza
 * uygulaması. Özel anahtar ve PIN kütüphaneye girmez; yalnız imza değeri geri döner.
 *
 * Sözleşme genel kriptografik imzalamadır; hiçbir operatöre, protokole ya da onay akışına bağlı değildir.
 * Asenkron akışlar (kullanıcı onayı beklenen imzalar) için `CadesHazirlik` serileştirilip saklanır ve imza
 * değeri sonradan `CadesOlusturucu::tamamla()` ile eklenir; bu arayüz yalnız eşzamanlı akış içindir.
 *
 * `Imzalayici` (tümleşik CAdES döndüren) sözleşmesi değişmeden kalır; `CadesImzalayici` ikisini bağlar.
 */
interface HariciImzalayici
{
    /**
     * @return string imza değeri: RSA için ham imza baytları; ECDSA için DER `Ecdsa-Sig-Value`
     *                (ham r‖s ise `Der::ecdsaHamdanDer()` ile çevrilmelidir)
     */
    public function imzala(CadesHazirlik $hazirlik): string;
}
