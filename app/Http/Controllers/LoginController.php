<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use App\Models\User;
use App\Models\ParentAccount;
use App\Models\DataPeserta;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Hash;
use Firebase\JWT\JWT;
use Illuminate\Support\Str;
use App\Models\MasterRole;

class LoginController extends Controller
{
    public function index(Request $request)
    {
        $next = $this->requestedNext($request);

        // Session putus tapi cookie cadangan masih valid: buat ulang session lalu
        // kembalikan user ke halaman yang tadi dibuka, tanpa form login.
        if ($next !== null) {
            \App\Http\Middleware\RestoreAuthFromCookie::attemptForPath($request, $next);
        }

        if (Auth::check()) {
            $target = $next !== null && \App\Support\AuthRedirect::userMayAccessPath(Auth::user(), $next)
                ? $next
                : \App\Support\AuthRedirect::dashboardPath();
            $request->session()->forget('url.intended');

            Log::info('login.page_bounce_back', [
                'user_id' => Auth::id(),
                'next' => $next,
                'target' => $target,
            ]);

            return redirect()->to($target);
        }

        try {
            $html = view('auth.login', ['next' => $next])->render();

            return response($html);
        } catch (\Throwable $e) {
            report($e);

            try {
                return response(view('auth.login-fallback', ['next' => $next])->render());
            } catch (\Throwable $e2) {
                report($e2);

                $token = '';
                try {
                    $token = csrf_token();
                } catch (\Throwable $e3) {
                }

                return response(
                    '<!DOCTYPE html><html><body>' .
                    '<form method="POST" action="' . e(url('/ServiceLogin')) . '">' .
                    '<input type="hidden" name="_token" value="' . e($token) . '">' .
                    '<input type="hidden" name="next" value="' . e((string) $next) . '">' .
                    '<input name="username" placeholder="Username" required>' .
                    '<input type="password" name="password" placeholder="Password" required>' .
                    '<button type="submit">Log In</button></form></body></html>',
                    200,
                    ['Content-Type' => 'text/html; charset=UTF-8']
                );
            }
        }
    }

    public function login(Request $request)
    {
        $credentials = $request->validate([
            'username' => ['required', 'string', 'max:100'],
            'password' => ['required', 'string', 'max:100'],
        ], [
            'username.required' => 'Username wajib diisi.',
            'password.required' => 'Password wajib diisi.',
            '*.string' => 'Username atau password salah.',
            '*.max' => 'Username atau password salah.',
        ]);

        // Pesan error mentah (SQL, nama tabel/kolom) tidak boleh sampai ke user; detailnya cukup di log.
        try {
            return $this->attemptLogin($request, $credentials);
        } catch (\Throwable $e) {
            report($e);
            Log::error('login.exception', [
                'username' => $credentials['username'],
                'ip' => $request->ip(),
                'class' => get_class($e),
                'message' => $e->getMessage(),
            ]);

            // Tabel admin `user` belum ada di DB → jangan tampil "gangguan" generik.
            $msg = $e->getMessage();
            if (str_contains($msg, "Table") && str_contains($msg, 'user') && str_contains($msg, "doesn't exist")) {
                return back()
                    ->withInput($request->only('username'))
                    ->with('login_error', 'Akun admin belum tersedia di database ini. Hubungi teknis untuk restore tabel user.');
            }

            return back()
                ->withInput($request->only('username'))
                ->with('login_error', 'Login sedang mengalami gangguan. Silakan coba beberapa saat lagi.');
        }
    }

    private function attemptLogin(Request $request, array $credentials)
    {
        $user = $this->resolveLoginAccount($credentials['username'], $credentials['password']);

        if (!$user) {
            Log::warning('login.failed', [
                'username' => $credentials['username'],
                'ip' => $request->ip(),
            ]);

            return back()
                ->withInput($request->only('username'))
                ->with('login_error', 'Username atau password salah.');
        }

        $role = (string) ($user->role ?? 'peserta');
        $redirectTo = $this->resolveRedirectPath($user);
        if ($redirectTo === null) {
            Log::warning('login.unknown_role', [
                'user_id' => $user->getAuthIdentifier(),
                'role' => $role,
            ]);

            return back()
                ->withInput($request->only('username'))
                ->with('login_error', 'Akun Anda belum dapat digunakan. Silakan hubungi admin.');
        }

        if ($role === 'peserta') {
            $peserta = $user instanceof DataPeserta
                ? $user
                : DataPeserta::where('id_user', $user->getAuthIdentifier())->first();

            if ($peserta) {
                $this->syncStatusBayar($peserta);

                if ((int) $peserta->status_paid === 0) {
                    $jwtKey = config('services.psb.jwt_key', '53c2f9aace5478a11815c65fcdb1a3dc29b60c3e102489384e3c1701f4355fa4');
                    $payload = ['nomor_pendaftaran' => $peserta->no_pendaftaran];
                    $token = JWT::encode($payload, $jwtKey, 'HS256');
                    $link = url("PmbMstPendaftarans/success_enroll/{$token}");

                    Log::info('login.need_payment', [
                        'user_id' => $user->getAuthIdentifier(),
                        'no_pendaftaran' => $peserta->no_pendaftaran,
                    ]);

                    return redirect('/ServiceLogin')->with([
                        'need_payment' => true,
                        'redirect_link' => $link,
                    ]);
                }
            }
        }

        // Set role dulu supaya SpmbUserProvider bisa resolve ulang dari session.
        $request->session()->put('auth_backup_uid', (int) $user->getAuthIdentifier());
        $request->session()->put('auth_backup_role', $role);
        Auth::login($user, false);
        $request->session()->regenerate();
        $request->session()->put('auth_backup_uid', (int) $user->getAuthIdentifier());
        $request->session()->put('auth_backup_role', $role);

        // Cookie cadangan: session file kadang kosong saat klik menu
        $uid = (int) $user->getAuthIdentifier();
        cookie()->queue(\App\Http\Middleware\RestoreAuthFromCookie::makeCookie($uid, $role));
        if ($role !== 'peserta') {
            cookie()->queue(\App\Http\Middleware\RestoreAuthFromCookie::makeStaffCookie($uid, $role));
        }

        $intendedRaw = $request->session()->get('url.intended');
        $target = $this->resolvePostLoginRedirect($request, $redirectTo);

        Log::info('login.success', [
            'user_id' => $uid,
            'username' => $user->username ?? null,
            'role' => $role,
            'auth_check' => Auth::check(),
            'session_id' => $request->session()->getId(),
            'url_intended_raw' => $intendedRaw,
            'redirect_to' => $target,
        ]);

        return redirect()->to($target);
    }

    public function logout(Request $request)
    {
        Log::info('logout', [
            'user_id' => Auth::id(),
            'ip' => $request->ip(),
        ]);

        Auth::logout();

        $request->session()->forget(['auth_backup_uid', 'auth_backup_role']);
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/ServiceLogin')
            ->with('success', 'Anda berhasil logout.')
            ->withCookie(\App\Http\Middleware\RestoreAuthFromCookie::forgetCookie())
            ->withCookie(\App\Http\Middleware\RestoreAuthFromCookie::forgetStaffCookie());
    }

    /**
     * Selalu ke dashboard role. Abaikan url.intended yang ke home/login/publik.
     */
    private function resolvePostLoginRedirect(Request $request, string $defaultPath): string
    {
        $default = '/' . ltrim($defaultPath, '/');
        $user = Auth::user();

        // url.intended (session) bisa ikut hilang kalau session putus; `next` dari form jadi cadangan.
        $candidates = array_filter([
            \App\Support\AuthRedirect::safeRelativeUrl($request->session()->pull('url.intended')),
            $this->requestedNext($request),
        ]);

        foreach ($candidates as $candidate) {
            if ($user && \App\Support\AuthRedirect::userMayAccessPath($user, $candidate)) {
                return $candidate;
            }
        }

        if ($candidates) {
            Log::info('login.ignore_intended', [
                'intended' => array_values($candidates),
                'reason' => 'wrong_role_or_public',
                'role' => $user->role ?? null,
                'fallback' => $default,
            ]);
        }

        return $default;
    }

    private function requestedNext(Request $request): ?string
    {
        $next = \App\Support\AuthRedirect::safeRelativeUrl($request->input('next'));

        if ($next === null || \App\Support\AuthRedirect::isPublicBouncePath($next)) {
            return null;
        }

        return $next;
    }

    private function resolveLoginAccount(string $username, string $password): ?Authenticatable
    {
        $wa = preg_replace('/\D+/', '', $username) ?: $username;
        $looksLikePhone = (bool) preg_match('/^\d{8,}$/', $wa);

        // Admin/username teks: cek tabel user dulu supaya tidak gagal kalau parents belum ada.
        if (!$looksLikePhone) {
            $admin = $this->matchUserAccount($username, $wa, $password);
            if ($admin) {
                return $admin;
            }
        }

        try {
            $peserta = DataPeserta::where('no_hp', $wa)->orderByDesc('id')->first()
                ?? DataPeserta::where('no_hp', $username)->orderByDesc('id')->first();
            if ($peserta) {
                $plain = (string) ($peserta->getAttributes()['plain_password'] ?? '');
                if ($plain !== '' && hash_equals($plain, $password)) {
                    return $peserta;
                }
                $hash = (string) ($peserta->getAttributes()['password'] ?? '');
                if ($hash !== '' && Hash::check($password, $hash)) {
                    return $peserta;
                }
            }
        } catch (\Throwable $e) {
            // tabel/kolom data_peserta belum siap
        }

        try {
            $parent = ParentAccount::where('no_wa', $wa)->where('status', 'active')->first()
                ?? ParentAccount::where('no_wa', $username)->where('status', 'active')->first();
            if ($parent) {
                $plain = (string) ($parent->getAttributes()['plain_password'] ?? '');
                if ($plain !== '' && hash_equals($plain, $password)) {
                    return $parent;
                }
                if (Hash::check($password, (string) $parent->password)) {
                    return $parent;
                }
            }
        } catch (\Throwable $e) {
            // tabel parents belum ada di DB ini
        }

        if ($looksLikePhone) {
            return $this->matchUserAccount($username, $wa, $password);
        }

        return null;
    }

    private function matchUserAccount(string $username, string $wa, string $password): ?Authenticatable
    {
        try {
            $user = User::where('username', $username)->first()
                ?? ($wa !== $username ? User::where('username', $wa)->first() : null);
            if (!$user) {
                return null;
            }
            $plain = (string) ($user->getAttributes()['plain_password'] ?? $user->plain_password ?? '');
            if ($plain !== '' && hash_equals($plain, $password)) {
                return $user;
            }
            if (Hash::check($password, (string) $user->password)) {
                return $user;
            }
        } catch (\Throwable $e) {
            // tabel user belum ada
        }

        return null;
    }

    private function resolveRedirectPath(Authenticatable $user): ?string
    {
        $userRole = (string) ($user->role ?? '');

        if ($userRole === 'admin') {
            return '/pages/display/home';
        }

        if ($userRole === 'peserta') {
            return '/pages/dashboard';
        }

        $role = MasterRole::whereRaw('LOWER(nama_role) = ?', [strtolower($userRole)])->first();
        if (!$role) {
            $compact = strtolower(preg_replace('/[\s\-]+/', '', $userRole));
            $role = MasterRole::get()->first(function ($r) use ($compact) {
                return strtolower(preg_replace('/[\s\-]+/', '', (string) $r->nama_role)) === $compact;
            });
        }
        if ($role) {
            return '/pages/display/home/' . Str::slug($role->nama_role, '-');
        }

        return null;
    }

    private function syncStatusBayar(DataPeserta $peserta): void
    {
        $jwtKey = config('services.psb.jwt_key', '53c2f9aace5478a11815c65fcdb1a3dc29b60c3e102489384e3c1701f4355fa4');
        $payload = ['nomor_pendaftaran' => $peserta->no_pendaftaran];
        $tokenCek = JWT::encode($payload, $jwtKey, 'HS256');

        try {
            $response = Http::timeout(8)
                ->connectTimeout(5)
                ->withHeaders(['Content-Type' => 'application/json'])
                ->post(config('services.psb.ws_url'), [
                    'token' => $tokenCek,
                    'method' => 'CekTagihan',
                ]);

            if (!$response->successful()) {
                return;
            }

            $result = $response->json();

            if (!isset($result['status'], $result['data'][0]) || (int) $result['status'] !== 200) {
                return;
            }

            $statusBayar = $result['data'][0]['StatusBayar'] ?? null;
            $tanggalBayar = $result['data'][0]['TanggalBayar'] ?? null;

            if ($statusBayar === null) {
                return;
            }

            if ((string) $statusBayar === '1') {
                $peserta->status_paid = 1;
                if ($tanggalBayar) {
                    $peserta->tgl_bayar_daftar = $tanggalBayar;
                }
                $peserta->save();
            } elseif ((string) $statusBayar === '0' && (int) $peserta->status_paid !== 1) {
                $peserta->status_paid = 0;
                $peserta->save();
            }
        } catch (\Throwable $e) {
            Log::warning('login.sync_bayar_failed', [
                'peserta_id' => $peserta->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
