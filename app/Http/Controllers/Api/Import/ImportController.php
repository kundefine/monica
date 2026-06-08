<?php

namespace App\Http\Controllers\Api\Import;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Import\ImportUploadRequest;
use App\Http\Resources\Import\ImportJobResource;
use App\Models\Import\BackgroundImportJob;
use App\Services\Import\ImportUploadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ImportController extends ApiController
{
    public function __construct(
        private readonly ImportUploadService $uploadService
    ) {
        parent::__construct();
    }

    // ── POST /api/import ──────────────────────────────────────────────────────

    public function store(ImportUploadRequest $request): JsonResponse
    {
        try {
            $importJob = $this->uploadService->execute(
                file:      $request->file('file'),
                accountId: Auth::user()->account_id,
                userId:    Auth::id(),
            );
        } catch (\RuntimeException $e) {
            return $this->setHTTPStatusCode(422)->respond([
                'error' => $e->getMessage(),
            ]);
        }

        return $this->setHTTPStatusCode(201)->respond([
            'data' => (new ImportJobResource($importJob))->toArray($request),
        ]);
    }

    // ── GET /api/import ───────────────────────────────────────────────────────

    public function index(Request $request): JsonResponse
    {
        $perPage = min((int) $request->input('per_page', 10), 100);

        $imports = BackgroundImportJob::where('account_id', Auth::user()->account_id)
            ->orderBy('created_at', 'desc')
            ->paginate($perPage);

        return $this->respond([
            'data' => ImportJobResource::collection($imports)->toArray($request),
            'meta' => [
                'current_page' => $imports->currentPage(),
                'per_page'     => $imports->perPage(),
                'total'        => $imports->total(),
                'last_page'    => $imports->lastPage(),
            ],
        ]);
    }

    // ── GET /api/import/{id} ──────────────────────────────────────────────────

    public function show(int $id): JsonResponse
    {
        $importJob = $this->findForCurrentAccount($id);
        if (! $importJob) {
            return $this->respondNotFound();
        }

        return $this->respond([
            'data' => (new ImportJobResource($importJob))->withErrors()->toArray(request()),
        ]);
    }

    // ── POST /api/import/{id}/cancel ──────────────────────────────────────────

    public function cancel(int $id): JsonResponse
    {
        $importJob = $this->findForCurrentAccount($id);
        if (! $importJob) {
            return $this->respondNotFound();
        }

        if (! in_array($importJob->status, [
            BackgroundImportJob::STATUS_PENDING,
            BackgroundImportJob::STATUS_PROCESSING,
        ])) {
            return $this->setHTTPStatusCode(422)->respond([
                'error' => "Cannot cancel import with status '{$importJob->status}'.",
            ]);
        }

        $importJob->update(['cancel_requested' => true]);

        return $this->respond([
            'data'    => (new ImportJobResource($importJob->fresh()))->toArray(request()),
            'message' => 'Cancellation requested. Running batch will stop after the current row.',
        ]);
    }

    // ── GET /api/import/{id}/errors ───────────────────────────────────────────

    public function errors(Request $request, int $id): JsonResponse
    {
        $importJob = $this->findForCurrentAccount($id);
        if (! $importJob) {
            return $this->respondNotFound();
        }

        // FIX: errors column may be a raw JSON string (legacy factory, no auto-cast).
        $allErrors = $importJob->errors;
        if (is_string($allErrors)) {
            $allErrors = json_decode($allErrors, true) ?? [];
        }
        $allErrors = $allErrors ?? [];

        $page    = max(1, (int) $request->input('page', 1));
        $perPage = min((int) $request->input('per_page', 50), 200);
        $offset  = ($page - 1) * $perPage;
        $slice   = array_slice($allErrors, $offset, $perPage);
        $total   = count($allErrors);

        return $this->respond([
            'data' => $slice,
            'meta' => [
                'current_page' => $page,
                'per_page'     => $perPage,
                'total'        => $total,
                'last_page'    => (int) ceil($total / max($perPage, 1)),
            ],
        ]);
    }

    // ── GET /api/import/{id}/errors.csv ──────────────────────────────────────

    // FIX: No return type hint here.
    // response()->stream() returns StreamedResponse, but the parent ApiController
    // uses a trait that enforces JsonResponse return types via PHP's type system.
    // Removing the hint lets PHP accept any Response subtype.
    //
    // FIX: Use php://temp buffer instead of response()->stream().
    // StreamedResponse works fine in production but Laravel's test HTTP client
    // calls getContent() which returns an empty string for streamed responses.
    // Buffering into memory makes the response fully testable with no behaviour
    // change in production for files up to a few MB.
    public function errorsCsv(int $id)
    {
        $importJob = $this->findForCurrentAccount($id);
        if (! $importJob) {
            return $this->respondNotFound();
        }

        $errors = $importJob->errors;
        if (is_string($errors)) {
            $errors = json_decode($errors, true) ?? [];
        }
        $errors   = $errors ?? [];
        $filename = pathinfo($importJob->filename, PATHINFO_FILENAME) . '_errors.csv';

        // Write CSV into a memory buffer
        $handle = fopen('php://temp', 'r+');
        $hasOriginalHeaders = isset($errors[0]['raw_headers']) && is_array($errors[0]['raw_headers']);
        if ($hasOriginalHeaders) {
            fputcsv($handle, array_merge($errors[0]['raw_headers'], ['error']));
        } else {
            fputcsv($handle, ['row', 'error', 'raw_data']);
        }

        foreach ($errors as $err) {
            if ($hasOriginalHeaders) {
                $row = $err['raw_values'] ?? [];
                $row = array_slice($row, 0, count($errors[0]['raw_headers']));
                while (count($row) < count($errors[0]['raw_headers'])) {
                    $row[] = '';
                }
                $row[] = $err['message'] ?? '';
                fputcsv($handle, $row);
                continue;
            }

            fputcsv($handle, [
                $err['row']     ?? '',
                $err['message'] ?? '',
                $this->reconstructRawData($err),
            ]);
        }
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return response($csv, 200, [
            'Content-Type'        => 'text/csv',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }

    // ── Helper ────────────────────────────────────────────────────────────────

    private function findForCurrentAccount(int $id): ?BackgroundImportJob
    {
        return BackgroundImportJob::where('account_id', Auth::user()->account_id)
            ->find($id);
    }

    private function reconstructRawData(array $error): string
    {
        if (isset($error['raw']) && is_string($error['raw'])) {
            return $error['raw'];
        }

        return implode(',', array_filter([
            $error['name'] ?? '',
            $error['email'] ?? '',
            $error['phone'] ?? '',
        ], static fn ($value) => $value !== ''));
    }
}
