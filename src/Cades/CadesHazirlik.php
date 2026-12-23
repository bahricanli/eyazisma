<?php

namespace BahriCanli\EYazisma\Cades;

use BahriCanli\EYazisma\Enums\ImzaAlgoritmasi;
use BahriCanli\EYazisma\Enums\ImzaGirdisi;
use BahriCanli\EYazisma\Exceptions\EYazismaException;
use DateTimeImmutable;

/**
 * İmza değeri henüz alınmamış bir CAdES imzasının değişmez (immutable) hazırlık durumu.
 *
 * Sertifikaya, içeriğe, algoritmaya, politikaya ve imzalı niteliklere bağlıdır; farklı bir hazırlıktan gelen
 * imza değeri `CadesOlusturucu::tamamla()` tarafından reddedilir. Özel anahtar, PIN ya da başka bir gizli veri
 * içermez. İçerik (ör. EYP'de "Paket Özeti") durumun parçasıdır ve serileştirmeye girer.
 *
 * Asenkron akışlar için `serilestir()` / `coz()` sürümlü bir JSON üretir. Bütünlüğü saklayan uygulama
 * korumalıdır: `$anahtar` verilirse HMAC-SHA256 eklenir ve `coz()` bunu doğrular. Anahtarsız kullanımda
 * veri yalnız tutarlılık kontrolünden geçer, kimlik doğrulamasından değil.
 */
final class CadesHazirlik
{
    public const SURUM = 1;

    /**
     * @param  list<Sertifika>  $zincir
     *
     * @internal Nesneyi `CadesOlusturucu::hazirla()` üretir.
     */
    public function __construct(
        public readonly string $icerik,
        public readonly bool $ayrik,
        public readonly ImzaGirdisi $girdi,
        public readonly ImzaAlgoritmasi $algoritma,
        public readonly Sertifika $sertifika,
        public readonly array $zincir,
        public readonly ?ImzaPolitikasi $politika,
        public readonly DateTimeImmutable $imzaZamani,
        public readonly string $imzaliNitelikler,
    ) {
    }

    /**
     * Harici imzacının imzalayacağı ham veri: DER SET OF signedAttrs (etiket 0x31). Özeti imzacı alır.
     */
    public function imzalanacakVeri(): string
    {
        if ($this->girdi !== ImzaGirdisi::HamVeri) {
            throw new EYazismaException('Bu hazırlık özet kipinde; ham veri istenirse imza iki kez özetlenir. imzalanacakOzet() kullanın.');
        }

        return $this->imzaliNitelikler;
    }

    /**
     * Harici imzacının imzalayacağı hazır özet (signedAttrs'ın özeti). İmzacı bunu yeniden özetlememelidir.
     */
    public function imzalanacakOzet(): string
    {
        if ($this->girdi !== ImzaGirdisi::Ozet) {
            throw new EYazismaException('Bu hazırlık ham veri kipinde; özet istenirse imzacı özeti ikinci kez alır. imzalanacakVeri() kullanın.');
        }

        return hash($this->algoritma->ozet(), $this->imzaliNitelikler, true);
    }

    /**
     * Hazırlığı tanımlayan kısa, kararlı kimlik (ilişkilendirme için; güvenlik amaçlı değildir).
     */
    public function kimlik(): string
    {
        return substr(hash('sha256', $this->imzaliNitelikler), 0, 32);
    }

    public function serilestir(?string $anahtar = null): string
    {
        $veri = [
            'v' => self::SURUM,
            'icerik' => base64_encode($this->icerik),
            'ayrik' => $this->ayrik,
            'girdi' => $this->girdi->value,
            'algoritma' => $this->algoritma->value,
            'sertifika' => base64_encode($this->sertifika->der()),
            'zincir' => array_map(fn (Sertifika $s) => base64_encode($s->der()), $this->zincir),
            'politika' => $this->politika === null ? null : [
                'oid' => $this->politika->oid,
                'ozet' => base64_encode($this->politika->ozet),
                'algoritma' => $this->politika->ozetAlgoritmasi,
                'uri' => $this->politika->uri,
            ],
            'zaman' => $this->imzaZamani->format('Y-m-d\TH:i:s'),
            'nitelikler' => base64_encode($this->imzaliNitelikler),
        ];

        $govde = json_encode($veri, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        return json_encode([
            'govde' => $govde,
            'mac' => $anahtar === null ? null : hash_hmac('sha256', $govde, $anahtar),
        ], JSON_THROW_ON_ERROR);
    }

    public static function coz(string $metin, ?string $anahtar = null): self
    {
        try {
            $zarf = json_decode($metin, true, 8, JSON_THROW_ON_ERROR);
            $govde = $zarf['govde'] ?? null;

            if (! is_string($govde)) {
                throw new EYazismaException('Hazırlık durumu okunamadı.');
            }

            if ($anahtar !== null && ! (is_string($zarf['mac'] ?? null) && hash_equals(hash_hmac('sha256', $govde, $anahtar), $zarf['mac']))) {
                throw new EYazismaException('Hazırlık durumunun bütünlük doğrulaması başarısız.');
            }

            $v = json_decode($govde, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new EYazismaException('Hazırlık durumu okunamadı.');
        }

        if (($v['v'] ?? null) !== self::SURUM) {
            throw new EYazismaException('Desteklenmeyen hazırlık durumu sürümü.');
        }

        $coz = fn (mixed $deger) => is_string($deger) && ($ham = base64_decode($deger, true)) !== false
            ? $ham
            : throw new EYazismaException('Hazırlık durumunda geçersiz alan var.');

        $algoritma = ImzaAlgoritmasi::tryFrom((string) ($v['algoritma'] ?? '')) ?? throw new EYazismaException('Hazırlık durumunda bilinmeyen algoritma var.');
        $girdi = ImzaGirdisi::tryFrom((string) ($v['girdi'] ?? '')) ?? throw new EYazismaException('Hazırlık durumunda bilinmeyen girdi kipi var.');
        $politika = isset($v['politika']) && is_array($v['politika'])
            ? new ImzaPolitikasi((string) $v['politika']['oid'], $coz($v['politika']['ozet']), (string) $v['politika']['algoritma'], $v['politika']['uri'] ?? null)
            : null;
        $zaman = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', (string) ($v['zaman'] ?? ''), new \DateTimeZone('UTC'))
            ?: throw new EYazismaException('Hazırlık durumunda geçersiz zaman var.');
        $sertifikaDer = $coz($v['sertifika'] ?? null);
        $zincir = array_map(fn ($der) => Sertifika::pemden(Cades::pem($coz($der))), (array) ($v['zincir'] ?? []));

        $yeniden = CadesOlusturucu::hazirla(
            $coz($v['icerik'] ?? null),
            Sertifika::pemden(Cades::pem($sertifikaDer)),
            $algoritma,
            $politika,
            $zincir,
            $zaman,
            (bool) ($v['ayrik'] ?? false),
            $girdi,
        );

        if (! hash_equals($yeniden->imzaliNitelikler, $coz($v['nitelikler'] ?? null))) {
            throw new EYazismaException('Hazırlık durumu tutarsız: imzalı nitelikler yeniden üretilen değerle uyuşmuyor.');
        }

        return $yeniden;
    }
}
