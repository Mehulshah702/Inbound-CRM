<?php

namespace App\Pilot;

use App\Models\Document;
use Illuminate\Support\Facades\Http;

/**
 * Google Drive through Google's own sign-in (OAuth). Needs a client ID and secret from your Google Cloud project.
 * Pilot only gets access to the files it creates itself (scope drive.file), inside a folder called "Pilot Data Room".
 */
class GoogleDrive
{
    public static function configured(): bool
    {
        return (string) Settings::get('google_client_id', '') !== '' && (string) Settings::get('google_client_secret', '') !== '';
    }

    public static function connected(): bool
    {
        return self::configured() && (string) Settings::get('google_refresh_token', '') !== '';
    }

    public static function redirectUri(): string
    {
        return route('google.callback');
    }

    public static function authUrl(string $state): string
    {
        return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => Settings::get('google_client_id'), 'redirect_uri' => self::redirectUri(), 'response_type' => 'code',
            'scope' => 'https://www.googleapis.com/auth/drive.file', 'access_type' => 'offline', 'prompt' => 'consent', 'state' => $state,
        ]);
    }

    /** Swaps the code Google sends back for a long-lived token, then makes the data room folder. */
    public static function connect(string $code): void
    {
        $res = Http::asForm()->timeout(30)->post('https://oauth2.googleapis.com/token', [
            'code' => $code, 'client_id' => Settings::get('google_client_id'), 'client_secret' => Settings::get('google_client_secret'),
            'redirect_uri' => self::redirectUri(), 'grant_type' => 'authorization_code',
        ])->throw()->json();
        if (empty($res['refresh_token'])) {
            throw new \RuntimeException('Google did not send a long-lived token. Remove Pilot under myaccount.google.com → Security → Third-party access, then connect again.');
        }
        Settings::set('google_refresh_token', $res['refresh_token']);
        Settings::set('google_folder_id', '');
        self::folder();
    }

    public static function disconnect(): void
    {
        Settings::set('google_refresh_token', '');
        Settings::set('google_folder_id', '');
    }

    private static function token(): string
    {
        $res = Http::asForm()->timeout(30)->post('https://oauth2.googleapis.com/token', [
            'client_id' => Settings::get('google_client_id'), 'client_secret' => Settings::get('google_client_secret'),
            'refresh_token' => Settings::get('google_refresh_token'), 'grant_type' => 'refresh_token',
        ])->throw()->json();

        return (string) $res['access_token'];
    }

    private static function folder(?string $token = null): string
    {
        $id = (string) Settings::get('google_folder_id', '');
        if ($id !== '') {
            return $id;
        }
        $id = (string) Http::withToken($token ?? self::token())->timeout(30)->post('https://www.googleapis.com/drive/v3/files', ['name' => 'Pilot Data Room', 'mimeType' => 'application/vnd.google-apps.folder'])->throw()->json('id');
        Settings::set('google_folder_id', $id);

        return $id;
    }

    /** Uploads the document as a Google Doc (tables stay tables). Returns its link. */
    public static function upload(Document $doc): string
    {
        $token = self::token();
        $meta = json_encode(['name' => $doc->title, 'parents' => [self::folder($token)], 'mimeType' => 'application/vnd.google-apps.document']);
        $html = '<html><body><h1>'.e($doc->title).'</h1><p><i>'.e(($doc->agent?->name ?? 'Pilot').' · '.$doc->created_at->format('d M Y, H:i')).'</i></p>'.DataRoom::html($doc->body)
            .($doc->sources ? '<h2>Sources</h2><ul>'.collect($doc->sources)->map(fn ($s) => '<li><a href="'.e($s['url']).'">'.e($s['title']).'</a></li>')->implode('').'</ul>' : '').'</body></html>';
        $boundary = 'pilot'.bin2hex(random_bytes(8));
        $body = "--$boundary\r\nContent-Type: application/json; charset=UTF-8\r\n\r\n$meta\r\n--$boundary\r\nContent-Type: text/html; charset=UTF-8\r\n\r\n$html\r\n--$boundary--";
        $id = Http::withToken($token)->timeout(60)->withBody($body, "multipart/related; boundary=$boundary")
            ->post('https://www.googleapis.com/upload/drive/v3/files?uploadType=multipart')->throw()->json('id');

        return 'https://docs.google.com/document/d/'.$id.'/edit';
    }

    /** Uploads CSV text as a Google Sheet in the Pilot folder. Returns its link. */
    public static function uploadSheet(string $name, string $csv): string
    {
        $token = self::token();
        $meta = json_encode(['name' => $name, 'parents' => [self::folder($token)], 'mimeType' => 'application/vnd.google-apps.spreadsheet']);
        $boundary = 'pilot'.bin2hex(random_bytes(8));
        $body = "--$boundary\r\nContent-Type: application/json; charset=UTF-8\r\n\r\n$meta\r\n--$boundary\r\nContent-Type: text/csv; charset=UTF-8\r\n\r\n$csv\r\n--$boundary--";
        $id = Http::withToken($token)->timeout(90)->withBody($body, "multipart/related; boundary=$boundary")
            ->post('https://www.googleapis.com/upload/drive/v3/files?uploadType=multipart')->throw()->json('id');

        return 'https://docs.google.com/spreadsheets/d/'.$id.'/edit';
    }
}
