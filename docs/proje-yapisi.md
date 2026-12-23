# Proje yapısı

Bu kütüphane tek başına çalışmaz; aşağıdaki parçaların ortasında durur.

```
Tarayıcı (Firefox / Chrome eklentisi)
        │ çağırır
        ▼
eyazisma-imza (Go köprüsü)  ── akıllı karttan CAdES-BES / CAdES-T imzayı atar
        │ imzayı döndürür
        ▼
Uygulama (Dernek yazılımı, e-yazisma.com.tr)
        │ kullanır
        ▼
bahricanli/eyazisma (bu PHP kütüphanesi)
```

## Depolar

| Parça | Depo |
|---|---|
| PHP kütüphanesi (bu depo) | [bahricanli/eyazisma](https://github.com/bahricanli/eyazisma) |
| Dernek yazılımı | [dernekyazilimi/dernekyazilimi](https://github.com/dernekyazilimi/dernekyazilimi) |
| Go imza köprüsü | [bahricanli/eyazisma-imza](https://github.com/bahricanli/eyazisma-imza) |
| Firefox eklentisi | [bahricanli/eyazisma-imza-firefox](https://github.com/bahricanli/eyazisma-imza-firefox) |
| Chrome eklentisi (Chrome ve Firefox bağlantısı) | [bahricanli/eyazisma-imza-chrome](https://github.com/bahricanli/eyazisma-imza-chrome) |

e-yazisma.com.tr uygulamasının herkese açık bir deposu yoktur.

## Ayrıntı

- **Uygulamalar:** Dernek yazılımı ve e-yazisma.com.tr bu PHP kütüphanesini kullanır.
- **Elektronik imza:** İmzayı kullanıcının bilgisayarında [`eyazisma-imza`](https://github.com/bahricanli/eyazisma-imza) (Go) atar; Firefox ve Chrome eklentileri bu uygulamayı çağırır. Köprü yalnız CAdES-BES ve CAdES-T üretir.
- **Sunucu tarafı:** İmza sunucuya geldiğinde bu kütüphane okur, doğrular ve gerekirse X Long (imza) ya da A (mühür) düzeyine yükseltir. X Long ve A köprüye eklenmez.
- **Mobil imza:** Elektronik imzanın yanına mobil imza eklemek istendiği için kütüphane bu yönde genişletildi. `HariciImzalayici`, `CadesHazirlik` ve `CadesImzalayici` gibi imza üretim sınıfları bu yolun parçasıdır; elektronik imza yolunda doğrudan kullanılmasalar da silinmemelidir. Mobil imza operatörüne özgü kod bu kütüphanede yer almaz, yalnız genel imzalama sözleşmesi bulunur.
