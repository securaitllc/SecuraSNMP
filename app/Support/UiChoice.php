<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Which of the two interfaces a browser gets. See routes/web.php.
 *
 * While the released interface is the default, the next one is for accounts an
 * admin picked (and super admins). Such an account gets it without asking, unless
 * the browser chose the released one at /ui/classic. Before sign-in nobody is
 * known, so the browser's own choice stands for the login page; the next
 * interface sends an account that may not use it back here after sign-in.
 */
class UiChoice
{
    public static function isNext(Request $request): bool
    {
        if (! is_file(public_path('build-next/manifest.json'))) {
            return false;
        }

        $cookie = $request->cookie('nodus_ui');
        $user = $request->user();

        if ($user === null) {
            return ($cookie ?: config('app.ui_default')) === 'next';
        }

        return $user->canUseNextUi() && $cookie !== 'classic';
    }
}
