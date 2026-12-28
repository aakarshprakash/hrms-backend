<?php

namespace App\Services\Notifications;

use App\Models\DeviceToken;
use App\Support\Notifications\NotificationMessage;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Push through Firebase Cloud Messaging (HTTP v1) to raw FCM tokens -- browsers
 * that enabled push in the web app. Authenticates with a service-account key
 * (JWT -> OAuth2 access token, cached). Best effort, like ExpoPush: a failed push
 * never blocks anything; the notification is still in the bell.
 */
class FcmPush
{
    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    public function __construct(private TenantContext $context)
    {
    }

    public static function configured(): bool
    {
        $path = self::credentialsPath();

        return $path !== null && is_readable($path);
    }

    /** @param  Collection<int, DeviceToken>  $devices */
    public function send(Collection $devices, NotificationMessage $message): void
    {
        if ($devices->isEmpty() || ! self::configured()) {
            return;
        }

        try {
            $account = $this->account();
            $accessToken = $this->accessToken($account);
        } catch (\Throwable $e) {
            report($e);

            return;
        }

        $url = 'https://fcm.googleapis.com/v1/projects/' . (config('services.fcm.project_id') ?: $account['project_id']) . '/messages:send';
        $dead = [];

        // shortcut: v1 has no multicast, one request per device; fine for a person's few browsers, batch via Http::pool if fan-out grows.
        foreach ($devices as $device) {
            try {
                $response = Http::withToken($accessToken)->acceptJson()->timeout(8)->post($url, ['message' => $this->payload($device->token, $message)]);
            } catch (\Throwable $e) {
                report($e);

                continue;
            }

            if ($response->successful()) {
                continue;
            }
            if (self::tokenIsDead($response->status(), (array) $response->json('error', []))) {
                $dead[] = $device->id;
            } else {
                report(new RuntimeException("FCM send failed ({$response->status()}): " . mb_strimwidth($response->body(), 0, 300)));
            }
        }

        if ($dead) {
            $this->context->withoutScoping(fn () => DeviceToken::whereIn('id', $dead)->delete());
        }
    }

    /** Title + body for the system notification; data.link is the in-app route a tap opens. */
    public function payload(string $token, NotificationMessage $message): array
    {
        return [
            'token' => $token,
            'notification' => ['title' => $message->title, 'body' => $message->body],
            // FCM data values must all be strings.
            'data' => ['event' => $message->event, 'link' => (string) ($message->link ?? '/')],
            'android' => ['priority' => 'high'],
            'webpush' => ['headers' => ['Urgency' => 'high']],
        ];
    }

    /** UNREGISTERED (app/browser gone) or a malformed token: stop sending to it. Other errors are ours or transient. */
    public static function tokenIsDead(int $status, array $error): bool
    {
        $codes = collect($error['details'] ?? [])->pluck('errorCode')->filter()->all();
        if ($status === 404 || in_array('UNREGISTERED', $codes, true)) {
            return true;
        }

        return in_array('INVALID_ARGUMENT', $codes, true) && str_contains((string) ($error['message'] ?? ''), 'registration token');
    }

    private static function credentialsPath(): ?string
    {
        $path = config('services.fcm.credentials');
        if (! $path) {
            return null;
        }

        return str_starts_with($path, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) ? $path : base_path($path);
    }

    /** @return array{client_email: string, private_key: string, project_id: string, token_uri?: string} */
    private function account(): array
    {
        $account = json_decode((string) file_get_contents(self::credentialsPath()), true);
        if (! is_array($account) || empty($account['client_email']) || empty($account['private_key']) || empty($account['project_id'])) {
            throw new RuntimeException('FIREBASE_CREDENTIALS is not a Firebase service-account JSON key.');
        }

        return $account;
    }

    /** Google OAuth2 access token from the service account (valid 60 min, cached 50). */
    private function accessToken(array $account): string
    {
        return Cache::remember('fcm:access-token:' . md5($account['client_email']), now()->addMinutes(50), function () use ($account) {
            $tokenUri = $account['token_uri'] ?? 'https://oauth2.googleapis.com/token';
            $b64 = fn (string $v) => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
            $now = time();
            $unsigned = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])) . '.'
                . $b64(json_encode(['iss' => $account['client_email'], 'scope' => self::SCOPE, 'aud' => $tokenUri, 'iat' => $now, 'exp' => $now + 3600]));

            if (! openssl_sign($unsigned, $signature, $account['private_key'], OPENSSL_ALGO_SHA256)) {
                throw new RuntimeException('Could not sign the FCM token request with the service-account key.');
            }

            $token = Http::asForm()->acceptJson()->timeout(10)->post($tokenUri, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $unsigned . '.' . $b64($signature),
            ])->throw()->json('access_token');

            if (! is_string($token) || $token === '') {
                throw new RuntimeException('Google did not return an FCM access token.');
            }

            return $token;
        });
    }
}
