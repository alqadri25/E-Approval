<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\GoogleSyncService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class RestoreServerlessSession
{
    /**
     * Restore authenticated user from encrypted cookie fallback if container restarted
     * or user ID shifted during spreadsheet sync.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (!Auth::check() && $request->hasSession()) {
            $fallbackEmail = trim((string) $request->session()->get('auth_fallback_email', ''));
            $fallbackNrp = trim((string) $request->session()->get('auth_fallback_nrp', ''));

            if ($fallbackEmail !== '' || $fallbackNrp !== '') {
                $user = $this->findUser($fallbackEmail, $fallbackNrp);

                if (!$user && GoogleSyncService::isServerless()) {
                    try {
                        GoogleSyncService::syncUsersFromSpreadsheet(true);
                        $user = $this->findUser($fallbackEmail, $fallbackNrp);
                    } catch (\Throwable $e) {
                        // Ignore sync failure here; auth middleware will handle if still null
                    }
                }

                if ($user && ($user->aktif ?? 1)) {
                    try {
                        Auth::login($user, true);
                    } catch (\Throwable $e) {
                        Auth::setUser($user);
                    }
                }
            }
        }

        return $next($request);
    }

    private function findUser(string $email, string $nrp): ?User
    {
        if ($email !== '') {
            $u = User::whereRaw('LOWER(TRIM(email)) = ?', [strtolower($email)])->first();
            if ($u) {
                return $u;
            }
        }
        if ($nrp !== '') {
            return User::whereRaw('LOWER(TRIM(nrp)) = ?', [strtolower($nrp)])->first();
        }
        return null;
    }
}
