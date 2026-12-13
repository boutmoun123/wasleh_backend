<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\CompanyDocument;
use App\Models\Quota;
use App\Services\PrivateUploads;
use App\Services\PublishingAllowance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CompanyController extends Controller
{
    public function show(Request $request, PublishingAllowance $allowance): JsonResponse
    {
        $company = $request->user()->company?->load('quota', 'documents');
        if ($company) {
            $company->setAttribute('available_posts', $allowance->available($company->id));
        }

        return response()->json(['status' => 'success', 'data' => $company]);
    }

    public function save(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'], 'industry' => ['nullable', 'string', 'max:120'],
            'city' => ['nullable', 'string', 'max:120'], 'description' => ['nullable', 'string', 'max:3000'],
            'website' => ['nullable', 'url:http,https', 'max:255'],
            'registration_number' => ['nullable', 'string', 'max:100'],
        ]);
        $company = DB::transaction(function () use ($request, $data): Company {
            $company = Company::firstOrCreate(['user_id' => $request->user()->id], $data);
            $company = Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            abort_if($company->frozen_at !== null, 403, 'This company account is frozen.');
            $company->fill($data);
            if ($company->isDirty(['name', 'website', 'registration_number'])) {
                $company->fill(['verification_status' => 'pending', 'verified_at' => null, 'verification_note' => null]);
                $company->documents()->whereIn('review_status', ['pending', 'accepted'])->update([
                    'review_status' => 'superseded', 'review_note' => 'Company identity changed. Upload updated verification evidence.',
                    'retirement_eligible_at' => CompanyDocument::retirementDeadline(),
                ]);
            }
            $company->save();
            Quota::firstOrCreate(['company_id' => $company->id], ['available_posts' => 0]);

            return $company;
        }, 3);
        $request->user()->setRelation('company', $company);

        return response()->json(['status' => 'success', 'data' => $company], 200);
    }

    public function uploadDocument(Request $request, PrivateUploads $uploads): JsonResponse
    {
        $company = $request->user()->company;
        if (! $company) {
            return response()->json(['message' => 'Create company profile first.'], 422);
        }
        $data = $request->validate(['document' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
            'registration_number' => ['sometimes', 'required', 'string', 'max:100']]);
        $file = $request->file('document');
        $record = $uploads->write(function (array &$staged) use ($company, $file, $data, $uploads): CompanyDocument {
            $company = Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            abort_if($company->frozen_at !== null, 403, 'This company account is frozen.');
            $uploads->checkCompanyQuota($company, $file);
            $stored = $uploads->store($file, 'wasla/companies/'.$company->id, $staged);
            $company->documents()->whereIn('review_status', ['pending', 'accepted'])->update([
                'review_status' => 'superseded', 'review_note' => 'Replaced by newer verification evidence.',
                'retirement_eligible_at' => CompanyDocument::retirementDeadline(),
            ]);
            $record = $company->documents()->create([
                'original_name' => $stored['name'], 'disk' => $stored['disk'], 'path' => $stored['path'],
                'mime' => $stored['mime'], 'size' => $stored['size'],
            ]);
            $company->update(['verification_status' => 'pending', 'verified_at' => null,
                'registration_number' => $data['registration_number'] ?? $company->registration_number, 'verification_note' => null]);

            return $record;
        });

        return response()->json(['status' => 'success', 'data' => $record->only('id', 'original_name', 'review_status')], 201);
    }

    public function downloadDocument(Request $request, CompanyDocument $document): StreamedResponse
    {
        $company = $request->user()->company;
        abort_unless($company && $document->company_id === $company->id, 404);
        abort_unless(! $document->file_retired_at && Storage::disk($document->disk)->exists($document->path), 404);

        return Storage::disk($document->disk)->download($document->path, $document->original_name, ['X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }
}
