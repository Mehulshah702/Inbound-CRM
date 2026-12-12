<?php

namespace App\Exceptions;

use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Throwable;

class Handler extends ExceptionHandler
{
    /**
     * The list of the inputs that are never flashed to the session on validation exceptions.
     *
     * @var array<int, string>
     */
    protected $dontFlash = [
        'current_password',
        'password',
        'password_confirmation',
    ];

    /**
     * Register the exception handling callbacks for the application.
     */
    public function register(): void
    {
        $this->reportable(function (Throwable $e) {
            //
        });

        // Scripts (uploads, buttons) get the real reason instead of a bare "Server Error", so it can be shown and
        // fixed. Pilot runs on your own computer for you, so this is not shared with strangers.
        $this->renderable(function (\Throwable $e, $request) {
            if (! ($request->expectsJson() || $request->ajax()) || $e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface
                || $e instanceof \Illuminate\Validation\ValidationException || $e instanceof \Illuminate\Auth\AuthenticationException
                || $e instanceof \Illuminate\Auth\Access\AuthorizationException || $e instanceof \Illuminate\Session\TokenMismatchException
                || $e instanceof \Illuminate\Database\Eloquent\ModelNotFoundException) {
                return null;
            }

            return response()->json(['ok' => false, 'message' => 'Something went wrong: '.mb_substr($e->getMessage(), 0, 200).' (details are in storage/logs/laravel.log)'], 500);
        });

        // "419 Page Expired": the page was open so long that its security token went stale (or Pilot restarted).
        // Never show the bare error page: send a fresh token to scripts, and take people back to the form they were on.
        $this->renderable(function (\Symfony\Component\HttpKernel\Exception\HttpException $e, $request) {
            if ($e->getStatusCode() !== 419) {
                return null;
            }
            $request->session()->regenerateToken();
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['message' => 'Pilot refreshed this page\'s security token. Please try again.', 'token' => csrf_token(), 'retry' => true], 419);
            }
            if ($request->is('logout')) {
                auth()->logout();
                $request->session()->invalidate();

                return redirect('/login');
            }
            $msg = 'This page was open for a long time, so Pilot refreshed it. Please press the button again.';
            if ($request->is('login') || $request->is('setup')) {
                return redirect('/'.$request->path())->withInput($request->except('password', 'password_confirmation'))->withErrors(['email' => $msg]);
            }

            return redirect()->back()->withInput($request->except('password', 'password_confirmation', '_token'))->with('err', $msg);
        });
    }
}
