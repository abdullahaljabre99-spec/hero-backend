<?php

namespace App\Http\Controllers\Api;

use App\Application\Actions\Identity\AcceptCompanyUserInvitationAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Identity\AcceptCompanyUserInvitationRequest;
use Illuminate\Http\JsonResponse;

class CompanyUserInvitationController extends Controller
{
    public function accept(
        AcceptCompanyUserInvitationRequest $request,
        AcceptCompanyUserInvitationAction $action
    ): JsonResponse {
        $data = $request->validated();
        $action->execute($data['token'], $data['password']);

        return response()->json(['message' => 'تم تفعيل الحساب. يمكنك تسجيل الدخول الآن.']);
    }
}
