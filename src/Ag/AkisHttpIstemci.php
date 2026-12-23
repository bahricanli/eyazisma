<?php

namespace BahriCanli\EYazisma\Ag;

use BahriCanli\EYazisma\Contracts\HttpIstemci;
use BahriCanli\EYazisma\Exceptions\EYazismaException;

/**
 * PHP akışlarıyla çalışan varsayılan istemci; ek eklenti gerektirmez.
 *
 * Sertifika, OCSP ve CRL adresleri denetlenen belgenin içinden geldiği için güvenilmez girdidir; bu
 * yüzden istemci sunucu taraflı istek sahteciliğine (SSRF) karşı sertleştirilmiştir:
 *  - yalnız http/https, kullanıcı bilgisi içeren adres ve olağan dışı portlar reddedilir;
 *  - ad çözülür, yerel/özel/bağlantı-yerel/ayrılmış/metadata adresleri reddedilir ve bağlantı çözülen
 *    adrese kurulur (DNS yeniden bağlama saldırısına karşı), TLS sertifikası özgün ad için doğrulanır;
 *  - yönlendirmeler elle izlenir (en çok 3), her adım yeniden denetlenir, https'ten http'ye düşülmez;
 *  - yanıt boyutu ve süre sınırlıdır.
 * Kapalı bir ağda (kurum içi OCSP gibi) özel adreslere `ozelAdreslereIzin` ile bilerek izin verilir.
 */
final class AkisHttpIstemci implements HttpIstemci
{
    private const AZAMI_YONLENDIRME = 3;

    /**
     * @param  int  $zamanAsimi  saniye, her istek için
     * @param  int  $azamiBoyut  bayt; yanıt bundan büyükse reddedilir
     * @param  bool  $ozelAdreslereIzin  yerel/özel ağ adreslerine bağlanmaya izin ver (varsayılan: hayır)
     * @param  list<int>  $izinliPortlar  boş değilse yalnız bu portlara bağlanılır
     */
    public function __construct(
        private readonly int $zamanAsimi = 15,
        private readonly int $azamiBoyut = 5_242_880,
        private readonly bool $ozelAdreslereIzin = false,
        private readonly array $izinliPortlar = [],
    ) {
    }

    public function getir(string $adres): string
    {
        return $this->istek($adres, 'GET', null, []);
    }

    public function gonder(string $adres, string $govde, array $basliklar = []): string
    {
        return $this->istek($adres, 'POST', $govde, $basliklar);
    }

    /**
     * @param  array<string, string>  $basliklar
     */
    private function istek(string $adres, string $yontem, ?string $govde, array $basliklar): string
    {
        for ($yonlendirme = 0; $yonlendirme <= self::AZAMI_YONLENDIRME; $yonlendirme++) {
            [$durum, $yanitBasliklari, $icerik] = $this->tek($adres, $yontem, $govde, $basliklar);

            if (in_array($durum, [301, 302, 303, 307, 308], true)) {
                $hedef = $yanitBasliklari['location'] ?? throw new EYazismaException("$adres yönlendirme adresi vermedi.");
                $yeni = self::goreliCoz($adres, $hedef);

                if (str_starts_with(strtolower($adres), 'https://') && ! str_starts_with(strtolower($yeni), 'https://')) {
                    throw new EYazismaException("$adres https'ten http'ye yönlendirdi; reddedildi.");
                }

                // 301/302/303 sonrası POST, GET'e dönüşür; 307/308 yöntemi ve gövdeyi korur.
                if (in_array($durum, [301, 302, 303], true) && $yontem === 'POST') {
                    $yontem = 'GET';
                    $govde = null;
                    $basliklar = [];
                }

                $adres = $yeni;

                continue;
            }

            if ($durum >= 400 || $durum === 0) {
                throw new EYazismaException("$adres yanıt vermedi".($durum ? " (HTTP $durum)" : '').'.');
            }

            return $icerik;
        }

        throw new EYazismaException("$adres çok fazla yönlendirme yaptı.");
    }

    /**
     * @param  array<string, string>  $basliklar
     * @return array{0: int, 1: array<string, string>, 2: string}
     */
    private function tek(string $adres, string $yontem, ?string $govde, array $basliklar): array
    {
        $parca = parse_url($adres);

        if ($parca === false || ! isset($parca['scheme'], $parca['host'])
            || ! in_array(strtolower($parca['scheme']), ['http', 'https'], true)
            || isset($parca['user']) || isset($parca['pass'])) {
            throw new EYazismaException("Desteklenmeyen adres: $adres");
        }

        $https = strtolower($parca['scheme']) === 'https';
        $port = $parca['port'] ?? ($https ? 443 : 80);

        if ($this->izinliPortlar !== [] && ! in_array($port, $this->izinliPortlar, true)) {
            throw new EYazismaException("$adres izinli olmayan bir porta bağlanıyor ($port).");
        }

        $sunucu = trim($parca['host'], '[]');
        $ip = $this->guvenliAdresBul($sunucu, $adres);
        $hedefIp = str_contains($ip, ':') ? "[$ip]" : $ip;
        $yol = ($parca['path'] ?? '/').(isset($parca['query']) ? '?'.$parca['query'] : '');
        $url = ($https ? 'https' : 'http')."://$hedefIp:$port$yol";

        $satirlar = ['Host: '.$parca['host'].(isset($parca['port']) ? ':'.$parca['port'] : ''), 'Connection: close'];

        foreach ($basliklar as $ad => $deger) {
            if (preg_match('/[\r\n]/', $ad.$deger)) {
                throw new EYazismaException('Başlıkta satır sonu karakteri olamaz.');
            }

            $satirlar[] = $ad.': '.$deger;
        }

        $secenekler = [
            'method' => $yontem,
            'header' => implode("\r\n", $satirlar),
            'timeout' => $this->zamanAsimi,
            'ignore_errors' => true,
            'follow_location' => 0,
            'max_redirects' => 0,
        ];

        if ($govde !== null) {
            $secenekler['content'] = $govde;
        }

        $baglam = stream_context_create([
            'http' => $secenekler,
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $sunucu, 'SNI_enabled' => true, 'SNI_server_name' => $sunucu],
        ]);

        $akis = @fopen($url, 'rb', false, $baglam);

        if ($akis === false) {
            throw new EYazismaException("$adres yanıt vermedi.");
        }

        try {
            stream_set_timeout($akis, $this->zamanAsimi);
            $icerik = (string) stream_get_contents($akis, $this->azamiBoyut + 1);
            $ust = stream_get_meta_data($akis)['wrapper_data'] ?? [];
        } finally {
            fclose($akis);
        }

        if (strlen($icerik) > $this->azamiBoyut) {
            throw new EYazismaException("$adres yanıtı en çok izin verilen boyutu ({$this->azamiBoyut} bayt) aşıyor.");
        }

        $durum = 0;
        $basliklar = [];

        foreach (is_array($ust) ? $ust : [] as $satir) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $satir, $eslesme)) {
                $durum = (int) $eslesme[1];
                $basliklar = [];
            } elseif (str_contains((string) $satir, ':')) {
                [$ad, $deger] = explode(':', (string) $satir, 2);
                $basliklar[strtolower(trim($ad))] = trim($deger);
            }
        }

        return [$durum, $basliklar, $icerik];
    }

    /**
     * Adı çözer; her adres genel (yönlendirilebilir) değilse reddeder. Bağlantı için ilk adresi verir.
     */
    private function guvenliAdresBul(string $sunucu, string $adres): string
    {
        if (filter_var($sunucu, FILTER_VALIDATE_IP) !== false) {
            $adaylar = [$sunucu];
        } else {
            $adaylar = [];

            foreach (@dns_get_record($sunucu, DNS_A | DNS_AAAA) ?: [] as $kayit) {
                $adaylar[] = $kayit['ip'] ?? $kayit['ipv6'] ?? null;
            }

            $adaylar = array_values(array_filter($adaylar));

            if ($adaylar === []) {
                $ipv4 = gethostbynamel($sunucu) ?: [];
                $adaylar = $ipv4;
            }
        }

        if ($adaylar === []) {
            throw new EYazismaException("$adres adı çözülemedi.");
        }

        if (! $this->ozelAdreslereIzin) {
            foreach ($adaylar as $ip) {
                if (! self::genelAdres($ip)) {
                    throw new EYazismaException("$adres genel olmayan bir adrese ($ip) çözülüyor; reddedildi.");
                }
            }
        }

        return $adaylar[0];
    }

    /**
     * PHP'nin özel ve ayrılmış aralık bayrakları loopback, özel, bağlantı-yerel (169.254/16, bulut
     * metadata dahil), 0/8, 240/4 ve IPv6 karşılıklarını kapsar; ek olarak CGNAT ve IPv4-eşlenmiş
     * IPv6 adresleri ayrıca denetlenir.
     */
    public static function genelAdres(string $ip): bool
    {
        if (str_contains($ip, ':')) {
            $ikili = @inet_pton($ip);

            if ($ikili === false) {
                return false;
            }

            // ::ffff:a.b.c.d (IPv4-eşlenmiş) ve 64:ff9b::/96 (NAT64): gömülü IPv4 adresine göre karar ver.
            if (str_starts_with($ikili, str_repeat("\0", 10)."\xff\xff") || str_starts_with($ikili, "\x00\x64\xff\x9b".str_repeat("\0", 8))) {
                return self::genelAdres(inet_ntop(substr($ikili, 12)) ?: '0.0.0.0');
            }

            // fc00::/7 (ULA) ve fe80::/10 PHP bayraklarınca kapsanır; ek olarak 2002::/16 (6to4) gömülü adrese bakar.
            if (str_starts_with($ikili, "\x20\x02")) {
                return self::genelAdres(inet_ntop(substr($ikili, 2, 4)) ?: '0.0.0.0');
            }
        } else {
            $parcalar = array_map('intval', explode('.', $ip));

            // 100.64.0.0/10 (CGNAT) PHP bayraklarınca kapsanmaz.
            if (count($parcalar) === 4 && $parcalar[0] === 100 && $parcalar[1] >= 64 && $parcalar[1] <= 127) {
                return false;
            }
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    private static function goreliCoz(string $taban, string $hedef): string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $hedef)) {
            return $hedef;
        }

        $p = parse_url($taban);
        $kok = $p['scheme'].'://'.$p['host'].(isset($p['port']) ? ':'.$p['port'] : '');

        if (str_starts_with($hedef, '//')) {
            return $p['scheme'].':'.$hedef;
        }

        if (str_starts_with($hedef, '/')) {
            return $kok.$hedef;
        }

        return $kok.rtrim(dirname(($p['path'] ?? '/').'x'), '/').'/'.$hedef;
    }
}
