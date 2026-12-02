<?php

declare(strict_types=1);

namespace App\Providers;

/**
 * YouTube Data API v3: uploads a video (or a Short) with a resumable upload streamed from disk.
 * Each upload costs about 1,600 of the Google project's 10,000 daily quota units (about 6 uploads a day by default).
 */
final class YouTubeProvider extends AbstractProvider
{
    public function meta(): array
    {
        return ['name' => 'YouTube', 'color' => '#FF0000', 'letter' => 'Y', 'kind' => 'oauth', 'app' => 'google',
            'description' => 'Upload videos and Shorts to your YouTube channel.',
            'content_types' => ['video' => __('Video'), 'short' => __('Short (vertical, up to 3 minutes)')],
            'content_rules' => ['video' => ['media' => 'video', 'max_media' => 1], 'short' => ['media' => 'video', 'max_media' => 1]],
        ];
    }

    public function limits(array $meta = []): array
    {
        return ['text_max' => 5000, 'media_max' => 1, 'types' => ['video'], 'media_required' => true, 'single_video' => true,
            'max_bytes' => ['video' => 4 * 1024 * 1024 * 1024]];
    }

    /** Largest custom thumbnail YouTube accepts. */
    public const THUMB_MAX_BYTES = 2 * 1024 * 1024;

    /** Video categories that can be assigned to uploads (YouTube category ids). */
    public static function categories(): array
    {
        return [
            '1' => __('Film & Animation'), '2' => __('Autos & Vehicles'), '10' => __('Music'), '15' => __('Pets & Animals'),
            '17' => __('Sports'), '19' => __('Travel & Events'), '20' => __('Gaming'), '22' => __('People & Blogs'),
            '23' => __('Comedy'), '24' => __('Entertainment'), '25' => __('News & Politics'), '26' => __('Howto & Style'),
            '27' => __('Education'), '28' => __('Science & Technology'), '29' => __('Nonprofits & Activism'),
        ];
    }

    /** Languages offered for the video's title, description and audio. */
    public static function languages(): array
    {
        return [
            'en' => 'English', 'hi' => 'हिन्दी (Hindi)', 'bn' => 'বাংলা (Bengali)', 'ta' => 'தமிழ் (Tamil)', 'te' => 'తెలుగు (Telugu)',
            'mr' => 'मराठी (Marathi)', 'gu' => 'ગુજરાતી (Gujarati)', 'kn' => 'ಕನ್ನಡ (Kannada)', 'ml' => 'മലയാളം (Malayalam)',
            'pa' => 'ਪੰਜਾਬੀ (Punjabi)', 'ur' => 'اردو (Urdu)', 'or' => 'ଓଡ଼ିଆ (Odia)', 'as' => 'অসমীয়া (Assamese)',
            'ar' => 'العربية (Arabic)', 'de' => 'Deutsch', 'es' => 'Español', 'fr' => 'Français', 'id' => 'Bahasa Indonesia',
            'it' => 'Italiano', 'ja' => '日本語', 'ko' => '한국어', 'nl' => 'Nederlands', 'pl' => 'Polski', 'pt' => 'Português',
            'ru' => 'Русский', 'tr' => 'Türkçe', 'uk' => 'Українська', 'zh' => '中文',
        ];
    }

    public function options(array $meta = []): array
    {
        $playlists = [];
        foreach ((array) ($meta['playlists'] ?? []) as $pl) {
            $playlists[(string) $pl['id']] = (string) $pl['title'];
        }
        return [
            ['key' => 'title', 'label' => __('Video title'), 'type' => 'text', 'max' => 100, 'help' => __('Leave empty to use the first line of the text.')],
            ['key' => 'thumbnail', 'label' => __('Thumbnail'), 'type' => 'image', 'max_bytes' => self::THUMB_MAX_BYTES, 'mimes' => ['image/jpeg', 'image/png'],
                'help' => __('JPG or PNG, up to 2 MB. Best at 1280 × 720. Your channel must be verified on YouTube to use custom thumbnails.')],
            ['key' => 'privacy', 'label' => __('Visibility'), 'type' => 'select', 'required' => true, 'default' => 'public',
                'choices' => ['public' => __('Public'), 'unlisted' => __('Unlisted'), 'private' => __('Private')]],
            ['key' => 'playlist', 'label' => __('Playlist'), 'type' => 'select', 'dynamic' => true, 'choices' => $playlists, 'empty' => __('No playlist'),
                'help' => isset($meta['playlists']) ? ($playlists ? '' : __('No playlists found. Create one on YouTube, then reconnect this channel.')) : __('Reconnect this channel to load your playlists.')],
            ['key' => 'category', 'label' => __('Category'), 'type' => 'select', 'default' => '22', 'choices' => self::categories(), 'empty' => __('Default (People & Blogs)')],
            ['key' => 'language', 'label' => __('Video language'), 'type' => 'select', 'choices' => self::languages(), 'empty' => __('Not set')],
            ['key' => 'tags', 'label' => __('Tags'), 'type' => 'text', 'max' => 400, 'help' => __('Separate tags with commas.')],
            ['key' => 'made_for_kids', 'label' => __('Made for kids'), 'type' => 'checkbox', 'default' => false],
            ['key' => 'synthetic', 'label' => __('Contains realistic altered or AI-generated content'), 'type' => 'checkbox', 'default' => false],
            ['key' => 'embeddable', 'label' => __('Allow embedding on other websites'), 'type' => 'checkbox', 'default' => true],
            ['key' => 'notify', 'label' => __('Notify subscribers'), 'type' => 'checkbox', 'default' => true],
        ];
    }

    public function validate(string $text, array $media, array $meta = []): array
    {
        $errors = parent::validate($text, $media, $meta);
        if (preg_match('/[<>]/', $text)) {
            $errors[] = __('YouTube descriptions can’t contain < or >.');
        }
        return $errors;
    }

    public function authorizeUrl(array $app, string $redirectUri, string $state, string $codeChallenge): string
    {
        return GoogleOAuth::authorizeUrl($app, $redirectUri, $state, $codeChallenge, [
            'https://www.googleapis.com/auth/youtube.upload', 'https://www.googleapis.com/auth/youtube.readonly',
            // Needed only to add uploads to a playlist.
            'https://www.googleapis.com/auth/youtube.force-ssl',
        ]);
    }

    public function handleCallback(array $app, array $query, string $redirectUri, string $codeVerifier): array
    {
        $creds = GoogleOAuth::exchange($app, $query, $redirectUri, $codeVerifier, 'YouTube');
        $res = GoogleOAuth::check($this->http('GET', 'https://www.googleapis.com/youtube/v3/channels?part=snippet&mine=true', ['headers' => ['Authorization: Bearer ' . $creds['access_token']]]), 'YouTube');
        $accounts = [];
        foreach ((array) ($res['items'] ?? []) as $ch) {
            $accounts[] = [
                'external_id' => (string) $ch['id'], 'name' => (string) ($ch['snippet']['title'] ?? 'YouTube'),
                'username' => isset($ch['snippet']['customUrl']) ? (string) $ch['snippet']['customUrl'] : null,
                'avatar_url' => $ch['snippet']['thumbnails']['default']['url'] ?? null,
                'credentials' => $creds, 'meta' => ['playlists' => $this->playlists($creds['access_token'])],
            ];
        }
        if (!$accounts) {
            throw new ProviderException(__('This Google account has no YouTube channel. Create one on YouTube first.'));
        }
        return $accounts;
    }

    /**
     * The channel's own playlists (up to 200), for the playlist picker. A failure here never blocks connecting.
     * @return list<array{id:string,title:string}>
     */
    private function playlists(string $token): array
    {
        $out = [];
        $page = '';
        try {
            for ($i = 0; $i < 4; $i++) {
                $r = $this->http('GET', 'https://www.googleapis.com/youtube/v3/playlists?part=snippet&mine=true&maxResults=50' . ($page !== '' ? '&pageToken=' . rawurlencode($page) : ''), ['headers' => ['Authorization: Bearer ' . $token]]);
                if ($r['status'] < 200 || $r['status'] >= 300 || !is_array($r['json'])) {
                    break;
                }
                foreach ((array) ($r['json']['items'] ?? []) as $pl) {
                    if (isset($pl['id'])) {
                        $out[] = ['id' => (string) $pl['id'], 'title' => mb_substr((string) ($pl['snippet']['title'] ?? $pl['id']), 0, 150)];
                    }
                }
                $page = (string) ($r['json']['nextPageToken'] ?? '');
                if ($page === '') {
                    break;
                }
            }
        } catch (ProviderException) {
            // Network trouble: connect anyway; the playlist list fills in on the next reconnect.
        }
        return $out;
    }

    public function refresh(array $credentials, array $app): ?array
    {
        return GoogleOAuth::refresh($credentials, $app, 'YouTube');
    }

    public function metrics(array $credentials, string $externalId, array $meta = []): ?array
    {
        $j = GoogleOAuth::check($this->http('GET', 'https://www.googleapis.com/youtube/v3/videos?part=statistics&id=' . rawurlencode($externalId), ['headers' => ['Authorization: Bearer ' . $credentials['access_token']]]), 'YouTube');
        $s = $j['items'][0]['statistics'] ?? null;
        return $s ? ['views' => (int) ($s['viewCount'] ?? 0), 'likes' => (int) ($s['likeCount'] ?? 0), 'comments' => (int) ($s['commentCount'] ?? 0)] : null;
    }

    /** @return array{0:string,1:string} title (≤100, no < >) and description */
    public static function titleAndDescription(string $text, ?string $title, bool $short): array
    {
        $clean = static fn (string $s) => trim(str_replace(['<', '>'], '', $s));
        $t = $title !== null && trim($title) !== '' ? $title : (string) (preg_split("/\n/", trim($text))[0] ?? '');
        $t = mb_substr($clean($t), 0, 100) ?: 'Video';
        $d = $clean($text);
        if ($short && !preg_match('/#shorts\b/i', $t . ' ' . $d)) {
            $d = trim($d . "\n\n#Shorts");
        }
        return [$t, $d];
    }

    public function publish(array $credentials, string $text, array $media, array $meta = [], array $context = []): PublishResult
    {
        $video = $media[0] ?? null;
        if (!$video || $video['type'] !== 'video') {
            throw new ProviderException(__('Attach one video for YouTube.'));
        }
        $short = $this->type($context) === 'short';
        [$title, $desc] = self::titleAndDescription($text, $this->opt($context, 'title'), $short);
        $tags = array_values(array_filter(array_map('trim', explode(',', (string) $this->opt($context, 'tags', '')))));
        $category = (string) $this->opt($context, 'category', '22');
        $lang = (string) $this->opt($context, 'language', '');
        $snippet = ['title' => $title, 'description' => $desc, 'categoryId' => isset(self::categories()[$category]) ? $category : '22'];
        if ($tags) {
            $snippet['tags'] = array_slice($tags, 0, 30);
        }
        if (isset(self::languages()[$lang])) {
            $snippet['defaultLanguage'] = $lang;
            $snippet['defaultAudioLanguage'] = $lang;
        }
        $body = [
            'snippet' => $snippet,
            'status' => [
                'privacyStatus' => (string) $this->opt($context, 'privacy', 'public'),
                'selfDeclaredMadeForKids' => filter_var($this->opt($context, 'made_for_kids', false), FILTER_VALIDATE_BOOL),
                'containsSyntheticMedia' => filter_var($this->opt($context, 'synthetic', false), FILTER_VALIDATE_BOOL),
                'embeddable' => filter_var($this->opt($context, 'embeddable', true), FILTER_VALIDATE_BOOL),
            ],
        ];
        $auth = 'Authorization: Bearer ' . $credentials['access_token'];
        $notify = filter_var($this->opt($context, 'notify', true), FILTER_VALIDATE_BOOL) ? 'true' : 'false';
        $init = $this->http('POST', 'https://www.googleapis.com/upload/youtube/v3/videos?uploadType=resumable&part=snippet,status&notifySubscribers=' . $notify, [
            'json' => $body, 'headers' => [$auth, 'X-Upload-Content-Length: ' . (int) $video['size'], 'X-Upload-Content-Type: ' . $video['mime']],
        ]);
        GoogleOAuth::check($init, 'YouTube');
        $location = (string) ($init['headers']['location'] ?? '');
        if (!str_starts_with($location, 'https://')) {
            throw new ProviderException(__('YouTube didn’t return an upload address. Try again.'), true);
        }
        $up = GoogleOAuth::check($this->http('PUT', $location, ['infile' => $video['path'], 'headers' => [$auth, 'Content-Type: ' . $video['mime']], 'timeout' => 3600]), 'YouTube');
        $id = (string) ($up['id'] ?? '');
        if ($id === '') {
            throw new ProviderException(__('YouTube accepted the upload but returned no video id.'), true);
        }
        // The video is live from here on: thumbnail and playlist problems become notes, never a failed post.
        $notes = [];
        if (($note = $this->setThumbnail($auth, $id, $context)) !== null) {
            $notes[] = $note;
        }
        if (($note = $this->addToPlaylist($auth, $id, (string) $this->opt($context, 'playlist', ''))) !== null) {
            $notes[] = $note;
        }
        return new PublishResult($id, $short ? 'https://youtube.com/shorts/' . $id : 'https://www.youtube.com/watch?v=' . $id, $notes);
    }

    private function setThumbnail(string $auth, string $videoId, array $context): ?string
    {
        if ((string) $this->opt($context, 'thumbnail', '') === '') {
            return null;
        }
        $img = $context['option_media']['thumbnail'] ?? null;
        if (!$img || !is_file((string) $img['path'])) {
            return __('The video was published, but its thumbnail image is no longer in the media library, so YouTube picked one.');
        }
        if (!in_array($img['mime'], ['image/jpeg', 'image/png'], true) || (int) $img['size'] > self::THUMB_MAX_BYTES) {
            return __('The video was published, but the thumbnail must be a JPG or PNG under 2 MB, so YouTube picked one.');
        }
        try {
            $r = $this->http('POST', 'https://www.googleapis.com/upload/youtube/v3/thumbnails/set?uploadType=media&videoId=' . rawurlencode($videoId), [
                'infile' => $img['path'], 'headers' => [$auth, 'Content-Type: ' . $img['mime']], 'timeout' => 300,
            ]);
        } catch (ProviderException $e) {
            return __('The video was published, but the thumbnail couldn’t be uploaded ({error}). Set it in YouTube Studio.', ['error' => $e->getMessage()]);
        }
        if ($r['status'] >= 200 && $r['status'] < 300) {
            return null;
        }
        $reason = (string) ($r['json']['error']['errors'][0]['reason'] ?? '');
        if ($r['status'] === 403 || $reason === 'forbidden') {
            return __('The video was published, but YouTube didn’t accept the custom thumbnail. Verify your channel at youtube.com/verify, then set the thumbnail in YouTube Studio.');
        }
        return __('The video was published, but the thumbnail couldn’t be set ({error}). Set it in YouTube Studio.', ['error' => mb_substr((string) ($r['json']['error']['message'] ?? ('HTTP ' . $r['status'])), 0, 200)]);
    }

    private function addToPlaylist(string $auth, string $videoId, string $playlistId): ?string
    {
        if ($playlistId === '') {
            return null;
        }
        try {
            $r = $this->http('POST', 'https://www.googleapis.com/youtube/v3/playlistItems?part=snippet', [
                'json' => ['snippet' => ['playlistId' => $playlistId, 'resourceId' => ['kind' => 'youtube#video', 'videoId' => $videoId]]], 'headers' => [$auth],
            ]);
        } catch (ProviderException $e) {
            return __('The video was published, but couldn’t be added to the playlist ({error}).', ['error' => $e->getMessage()]);
        }
        if ($r['status'] >= 200 && $r['status'] < 300) {
            return null;
        }
        if ($r['status'] === 403) {
            return __('The video was published, but NextaPost isn’t allowed to add it to playlists yet. Reconnect the YouTube channel in Channels and allow access.');
        }
        if ($r['status'] === 404) {
            return __('The video was published, but the chosen playlist no longer exists.');
        }
        return __('The video was published, but couldn’t be added to the playlist ({error}).', ['error' => mb_substr((string) ($r['json']['error']['message'] ?? ('HTTP ' . $r['status'])), 0, 200)]);
    }
}
