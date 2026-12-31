<?php

namespace App\Http\Requests;

use App\Models\Site;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SiteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // The site being edited, when there is one. A site cannot be its own hub.
        $site = $this->route('site');
        $ownId = $site instanceof Site ? $site->id : $site;

        return [
            'name' => ['required', 'string', 'max:255'],
            'site_type' => ['nullable', 'in:hub,branch'],
            // A branch may home to a hub; must reference an actual hub site, and
            // never itself. (Legacy single-hub — kept for compatibility.)
            'hub_site_id' => ['nullable', 'exists:sites,id', Rule::notIn(array_filter([$ownId]))],
            // A branch can home to multiple hubs (Massey has 2).
            'hub_site_ids' => ['nullable', 'array'],
            'hub_site_ids.*' => ['integer', 'exists:sites,id'],
            'address' => ['nullable', 'string', 'max:255'],
            // Plain string + in: — never a DB enum (SQLite ignores them, MySQL 500s).
            'occupancy' => ['nullable', 'in:leased,owned'],
            'lease_end_date' => ['nullable', 'date'],
            'lease_notes' => ['nullable', 'string'],
            // 'sometimes': the classic screens never send it, and must not wipe it.
            'access_hours' => ['sometimes', 'nullable', 'string', 'max:120'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'notes' => ['nullable', 'string'],
        ];
    }
}
