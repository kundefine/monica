<?php

namespace App\Http\Requests\Import;

use Illuminate\Foundation\Http\FormRequest;

class ImportUploadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // auth middleware handles authentication
    }

    public function rules(): array
    {
        return [
            'file' => [
                'required',
                'file',
                // Accept vCard (.vcf/.vcard) and CSV
                'mimes:csv,txt,vcf,vcard',
                'max:' . config('monica.max_upload_size', 10240), // 10 MB default
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'file.required' => 'A CSV or vCard file is required.',
            'file.mimes'    => 'File must be a CSV or vCard file (.csv, .vcf, .vcard).',
            'file.max'      => 'File may not be larger than ' . config('monica.max_upload_size', 10240) . ' KB.',
        ];
    }
}
