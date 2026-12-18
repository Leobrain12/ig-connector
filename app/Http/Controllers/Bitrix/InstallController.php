<?php

namespace App\Http\Controllers\Bitrix;

use App\Actions\Bitrix\InstallPortal;
use App\Exceptions\BitrixApiException;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class InstallController extends Controller
{
    /**
     * Installation handler of the Bitrix24 application.
     *
     * Bitrix24 calls it either as a page inside the installation slider (fields AUTH_ID,
     * REFRESH_ID, member_id) or, for an application without an interface, as the
     * ONAPPINSTALL event (the same values inside `auth`).
     */
    public function __invoke(Request $request, InstallPortal $installPortal): Response
    {
        $refreshToken = $request->input('REFRESH_ID') ?? $request->input('auth.refresh_token');

        abort_if(blank($refreshToken) || ! is_string($refreshToken), 400, 'The installation request carries no refresh token.');

        try {
            $installPortal->handle(
                $refreshToken,
                $request->input('member_id') ?? $request->input('auth.member_id'),
                $request->input('auth.application_token'),
            );
        } catch (BitrixApiException) {
            abort(403, 'Bitrix24 did not confirm the installation.');
        }

        return response()->view('bitrix.install');
    }
}
