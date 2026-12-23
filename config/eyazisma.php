<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Belgeyi oluşturan
    |--------------------------------------------------------------------------
    |
    | EYazisma::yeni() ile başlatılan paketlerin "Olusturan" bilgisi.
    | tur: "tuzel" (dernek, vakıf, şirket; kimlik MERSİS numarasıdır) ya da
    | "kurum" (kamu kurumu; kimlik DETSİS'teki kurum kimlik kodudur).
    |
    */

    'olusturan' => [
        'tur' => env('EYAZISMA_OLUSTURAN_TUR', 'tuzel'),
        'kimlik' => env('EYAZISMA_OLUSTURAN_KIMLIK'),
        'kimlik_semasi' => env('EYAZISMA_OLUSTURAN_KIMLIK_SEMASI', 'MERSIS'),
        'ad' => env('EYAZISMA_OLUSTURAN_AD'),
        'iletisim' => [
            'telefon' => env('EYAZISMA_OLUSTURAN_TELEFON'),
            'e_posta' => env('EYAZISMA_OLUSTURAN_EPOSTA'),
            'kep_adresi' => env('EYAZISMA_OLUSTURAN_KEP'),
            'web_adresi' => env('EYAZISMA_OLUSTURAN_WEB'),
            'adres' => env('EYAZISMA_OLUSTURAN_ADRES'),
            'il' => env('EYAZISMA_OLUSTURAN_IL'),
            'ilce' => env('EYAZISMA_OLUSTURAN_ILCE'),
            'ulke' => env('EYAZISMA_OLUSTURAN_ULKE', 'Türkiye'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Belge doğrulama adresi
    |--------------------------------------------------------------------------
    |
    | Üstverinin "DogrulamaBilgisi" alanına yazılır; belge, belge Id değeriyle
    | (belge doğrulama kodu) bu adresten doğrulanabilmelidir.
    |
    */

    'dogrulama_adresi' => env('EYAZISMA_DOGRULAMA_ADRESI'),

    /*
    |--------------------------------------------------------------------------
    | Belge dili
    |--------------------------------------------------------------------------
    |
    | ISO 639-3 dil kodu.
    |
    */

    'dil' => env('EYAZISMA_DIL', 'tur'),

    /*
    |--------------------------------------------------------------------------
    | Rehber sürümü
    |--------------------------------------------------------------------------
    |
    | Paketin "Core" bileşenine yazılan e-Yazışma Teknik Rehberi sürümü.
    |
    */

    'surum' => env('EYAZISMA_SURUM', '2.0'),

    /*
    |--------------------------------------------------------------------------
    | Özet algoritmaları
    |--------------------------------------------------------------------------
    |
    | Her bileşen için iki özet alınır; biri sha512 olmalıdır.
    | Geçerli değerler: sha256, sha384, sha512.
    |
    */

    'ozet_algoritmalari' => ['sha256', 'sha512'],

    /*
    |--------------------------------------------------------------------------
    | İmza ve sertifika denetimi (v0.4.0)
    |--------------------------------------------------------------------------
    |
    | EYazisma::sertifikaDenetleyici() bu değerlerle kurulur. Güvenilir kökler uygulamanın
    | verdiği dizindeki PEM/CRT/CER dosyalarıdır; kütüphane kök sertifika taşımaz.
    | Mevcut anahtarlar değişmedi; bu bölüm eklenmiştir.
    |
    */

    'denetim' => [
        'guvenilir_koker_dizini' => env('EYAZISMA_KOK_DIZINI'),
        // Ara sertifikaların da OCSP/CRL ile iptal denetimi (kapatılırsa sonuç yine "belirsiz" olabilir).
        'ara_iptal_zorunlu' => env('EYAZISMA_ARA_IPTAL_ZORUNLU', true),
        // MD5/SHA-1 imzalı sertifika, OCSP ve CRL'e izin verir; yalnız eski belgeler için.
        'zayif_imza_izinli' => env('EYAZISMA_ZAYIF_IMZA_IZINLI', false),
        'http' => [
            'zaman_asimi' => env('EYAZISMA_HTTP_ZAMAN_ASIMI', 15),
            'azami_boyut' => env('EYAZISMA_HTTP_AZAMI_BOYUT', 5242880),
            // Yerel/özel ağ adreslerine (kurum içi OCSP/TSA) bağlanmaya izin verir. Varsayılan kapalı (SSRF koruması).
            'ozel_adreslere_izin' => env('EYAZISMA_HTTP_OZEL_ADRESLERE_IZIN', false),
        ],
    ],

];
