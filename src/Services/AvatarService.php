<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Crypto;
use App\Core\DB;
use App\Core\Http;
use App\Core\Logger;
use App\Providers\MetaGraph;
use App\Providers\ProviderException;
use App\Providers\ProviderFactory;

/**
 * Channel pictures are kept on this server.
 *
 * Facebook, Instagram and Threads hand out picture links that stop working after a few days,
 * so a remote link saved at connect time later shows as a broken image. Here the picture is
 * downloaded once into public/media/avatars and the channel points at that copy instead.
 */
final class AvatarService
{
    private const DIR = 'media/avatars';
    private const MAX_BYTES = 2 * 1024 * 1024;
    private const TYPES = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp'];

    public function __construct(private DB $db) {}

    /** True when the URL is one of our own stored copies. */
    public static function isLocal(?string $url): bool
    {
        return $url !== null && $url !== '' && str_contains($url, '/' . self::DIR . '/');
    }

    /**
     * Downloads a picture and returns the URL of the stored copy, or null if it can't be fetched
     * or isn't a real image. Never throws.
     */
    public function store(?string $remote): ?string
    {
        $remote = safe_url($remote);
        if ($remote === null || self::isLocal($remote)) {
            return null;
        }
        try {
            $r = Http::request('GET', $remote, ['timeout' => 15, 'headers' => ['Accept: image/*']]);
        } catch (\Throwable) {
            return null;
        }
        $body = (string) ($r['body'] ?? '');
        if ($r['status'] < 200 || $r['status'] >= 300 || $body === '' || strlen($body) > self::MAX_BYTES) {
            return null;
        }
        $info = @getimagesizefromstring($body);
        $ext = $info ? (self::TYPES[$info[2]] ?? null) : null;
        if ($ext === null) {
            return null;
        }
        $dir = APP_ROOT . '/public/' . self::DIR;
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return null;
        }
        $name = bin2hex(random_bytes(12)) . '.' . $ext;
        if (@file_put_contents($dir . '/' . $name, $body) !== strlen($body)) {
            @unlink($dir . '/' . $name);
            return null;
        }
        return abs_url(self::DIR . '/' . $name);
    }

    /** Removes a stored copy that is no longer used. */
    public static function forget(?string $url): void
    {
        if (!self::isLocal($url)) {
            return;
        }
        $file = basename((string) parse_url((string) $url, PHP_URL_PATH));
        if (preg_match('/^[a-f0-9]{24}\.(jpg|png|gif|webp)$/', $file)) {
            @unlink(APP_ROOT . '/public/' . self::DIR . '/' . $file);
        }
    }

    /**
     * A new picture link straight from the network, for channels whose saved link has expired.
     * Only Meta networks need this; for the others the saved link is simply tried again.
     */
    public function freshUrl(array $channel): ?string
    {
        $network = (string) $channel['network'];
        if (!in_array($network, ['facebook', 'instagram', 'instagram_direct', 'threads'], true)) {
            return safe_url($channel['avatar_url'] ?? null);
        }
        try {
            $c = Crypto::decryptJson((string) $channel['credentials_enc']);
            $token = (string) ($c['access_token'] ?? '');
            if ($token === '') {
                return null;
            }
            $j = match ($network) {
                'facebook' => MetaGraph::call('GET', rawurlencode((string) $c['page_id']) . '/picture', ['redirect' => 0, 'type' => 'large', 'access_token' => $token])['data']['url'] ?? null,
                'instagram' => MetaGraph::call('GET', rawurlencode((string) $c['ig_user_id']), ['fields' => 'profile_picture_url', 'access_token' => $token])['profile_picture_url'] ?? null,
                'instagram_direct' => $this->getJson('https://graph.instagram.com/me?' . http_build_query(['fields' => 'profile_picture_url', 'access_token' => $token]))['profile_picture_url'] ?? null,
                'threads' => $this->getJson('https://graph.threads.net/v1.0/me?' . http_build_query(['fields' => 'threads_profile_picture_url', 'access_token' => $token]))['threads_profile_picture_url'] ?? null,
            };
            return safe_url(is_string($j) ? $j : null);
        } catch (\Throwable) {
            return null;
        }
    }

    private function getJson(string $url): array
    {
        $r = Http::request('GET', $url, ['timeout' => 15]);
        return $r['status'] >= 200 && $r['status'] < 300 && is_array($r['json']) ? $r['json'] : [];
    }

    /**
     * Daily: moves pictures that are still remote links onto this server, and asks Meta for a new
     * link when the old one has already expired. Also repairs stored copies whose file went missing.
     * Returns how many channels were updated.
     */
    public function refreshAll(int $limit = 100): int
    {
        $done = 0;
        $rows = $this->db->all("SELECT * FROM channels WHERE status = 'active' ORDER BY id LIMIT " . max(1, $limit * 5));
        foreach ($rows as $ch) {
            if ($done >= $limit) {
                break;
            }
            $current = (string) ($ch['avatar_url'] ?? '');
            if (self::isLocal($current) && is_file(APP_ROOT . '/public/' . self::DIR . '/' . basename((string) parse_url($current, PHP_URL_PATH)))) {
                continue;
            }
            if ($current === '' && !in_array($ch['network'], ['facebook', 'instagram', 'instagram_direct', 'threads'], true)) {
                continue;
            }
            $local = self::isLocal($current) ? null : $this->store($current);
            if ($local === null && ($fresh = $this->freshUrl($ch)) !== null) {
                $local = $this->store($fresh);
            }
            if ($local !== null) {
                $this->db->update('channels', ['avatar_url' => mb_substr($local, 0, 700)], 'id = ?', [$ch['id']]);
                $done++;
            }
        }
        if ($done > 0) {
            Logger::info('Channel pictures saved locally', ['count' => $done]);
        }
        return $done;
    }
}
