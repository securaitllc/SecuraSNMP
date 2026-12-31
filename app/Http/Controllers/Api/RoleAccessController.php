<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Access;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class RoleAccessController extends Controller
{
    public function show(): JsonResponse
    {
        return response()->json($this->payload());
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'access' => ['required', 'array'],
            'access.*' => ['array'],
            'access.*.*' => ['boolean'],
        ]);

        $wanted = [];
        foreach ($data['access'] as $role => $features) {
            validator(['role' => $role], ['role' => [Rule::in(Access::ROLES)]])->validate();
            foreach ($features as $feature => $allowed) {
                validator(['feature' => $feature], ['feature' => [Rule::in(array_keys(Access::FEATURES))]])->validate();
                $wanted[$role][$feature] = (bool) $allowed;
            }
        }

        // An option that depends on another cannot be on alone: the screen would show
        // it as given while every request for it is refused.
        if ($unmet = Access::unmetNeed($wanted)) {
            [$role, $feature, $needed] = $unmet;
            abort(422, sprintf('"%s" needs "%s". Turn both on for %s, or both off.', Access::FEATURES[$feature][0], Access::FEATURES[$needed][0], $role));
        }

        Access::save($wanted);

        return response()->json($this->payload());
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        $features = [];
        foreach (Access::FEATURES as $key => [$label, $group, $default]) {
            $row = ['key' => $key, 'label' => $label, 'group' => $group, 'default_role' => $default, 'roles' => []];
            foreach (Access::ROLES as $role) {
                $byDefault = Access::byDefault($role, $key);
                $row['roles'][$role] = [
                    'allowed' => Access::override($role, $key) ?? $byDefault,
                    'default' => $byDefault,
                ];
            }
            $features[] = $row;
        }

        return ['roles' => Access::ROLES, 'features' => $features];
    }
}
