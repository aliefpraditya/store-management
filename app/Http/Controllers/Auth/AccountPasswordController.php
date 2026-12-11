<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ChangePasswordRequest;
use App\Services\UserService;
use Illuminate\Http\RedirectResponse;

class AccountPasswordController extends Controller
{
    public function __invoke(ChangePasswordRequest $request, UserService $userService): RedirectResponse
    {
        $userService->changePassword($request->user(), $request->string('password')->toString());

        return back()->with('success', 'Password diganti. Perangkat lain harus masuk lagi.');
    }
}
