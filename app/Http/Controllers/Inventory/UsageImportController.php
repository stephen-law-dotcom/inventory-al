<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Imports\UsageRowsImport;
use App\Models\UsageImportBatch;
use App\Services\InventoryPageContextService;
use App\Services\UsageImportService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class UsageImportController extends Controller
{
    public function __construct(
        private readonly UsageImportService $imports,
        private readonly InventoryPageContextService $pages,
    ) {}

    /**
     * Mengunduh template Excel yang berisi referensi master sesuai akses pengguna.
     */
    public function template()
    {
        $this->ensurePermission();
        $spreadsheet = $this->imports->template(auth()->user());

        return response()->streamDownload(function () use ($spreadsheet) {
            (new Xlsx($spreadsheet))->save('php://output');
            $spreadsheet->disconnectWorksheets();
        }, 'template-import-pemakaian.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * Membaca file dan menampilkan hasil validasi sebelum data disimpan.
     */
    public function preview(Request $request)
    {
        $this->ensurePermission();
        $data = $request->validate([
            'mode' => ['required', Rule::in([UsageImportBatch::MODE_OPERATIONAL, UsageImportBatch::MODE_HISTORY])],
            'period' => ['required', 'date_format:Y-m'],
            'import_file' => ['required', 'file', 'mimes:xlsx,xls,csv', 'max:5120'],
        ]);

        try {
            $reader = new UsageRowsImport;
            Excel::import($reader, $request->file('import_file'));
            $preview = $this->imports->preview($reader->rows, $data['mode'], $data['period'], auth()->user());
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            report($exception);

            return back()->withErrors([
                'import_file' => 'File tidak dapat dibaca. Gunakan template terbaru dan pastikan format file tidak rusak.',
            ])->withInput();
        }

        $token = null;
        if ($preview['errors'] === []) {
            $token = (string) Str::uuid();
            $payload = $preview + [
                'user_id' => auth()->id(),
                'original_name' => $request->file('import_file')->getClientOriginalName(),
                'expires_at' => now()->addHours(2)->toIso8601String(),
            ];
            Storage::disk('local')->put($this->previewPath($token), json_encode($payload, JSON_THROW_ON_ERROR));
        }

        $scope = $this->pages->scope();

        return view('inventory.usage.import-preview', array_merge(
            $this->pages->base('usage', $scope),
            compact('preview', 'token'),
        ));
    }

    /**
     * Menyimpan preview yang valid dan menghapus berkas preview sementara.
     */
    public function confirm(Request $request)
    {
        $this->ensurePermission();
        $data = $request->validate(['token' => ['required', 'uuid']]);
        try {
            $payload = $this->loadPreview($data['token']);
            $batch = $this->imports->import($payload, auth()->user());
        } catch (ValidationException $exception) {
            return redirect()->route('usage')->withErrors($exception->errors());
        }
        Storage::disk('local')->delete($this->previewPath($data['token']));

        $stockMessage = $batch->mode === UsageImportBatch::MODE_OPERATIONAL
            ? ' Stok camp sudah dikurangi sesuai transaksi.'
            : ' Saldo stok tidak diubah karena menggunakan mode histori.';

        $periodStart = CarbonImmutable::createFromFormat('!Y-m', $batch->period)->startOfMonth();
        $redirectFilters = [
            'date_from' => $periodStart->toDateString(),
            'date_to' => $periodStart->endOfMonth()->toDateString(),
        ];
        if ($periodStart->isBefore(now()->startOfMonth())) {
            $redirectFilters['tab'] = 'history';
        }

        return redirect()->route('usage', $redirectFilters)
            ->with('success', number_format($batch->row_count, 0, ',', '.').' baris pemakaian berhasil diimpor.'.$stockMessage);
    }

    /**
     * Membatalkan preview tanpa menyimpan transaksi pemakaian.
     */
    public function cancel(Request $request)
    {
        $this->ensurePermission();
        $data = $request->validate(['token' => ['required', 'uuid']]);
        $this->loadPreview($data['token']);
        Storage::disk('local')->delete($this->previewPath($data['token']));

        return redirect()->route('usage')->with('success', 'Preview import dibatalkan. Tidak ada data yang disimpan.');
    }

    /**
     * Memuat preview milik pengguna serta memastikan token belum kedaluwarsa.
     */
    private function loadPreview(string $token): array
    {
        $path = $this->previewPath($token);
        abort_unless(Storage::disk('local')->exists($path), 404);

        $payload = json_decode(Storage::disk('local')->get($path), true, flags: JSON_THROW_ON_ERROR);
        abort_unless((int) ($payload['user_id'] ?? 0) === (int) auth()->id(), 403);

        if (now()->isAfter($payload['expires_at'] ?? now()->subSecond())) {
            Storage::disk('local')->delete($path);
            throw ValidationException::withMessages([
                'import_file' => 'Preview import sudah kedaluwarsa. Unggah ulang file.',
            ]);
        }

        if (($payload['errors'] ?? []) !== []) {
            throw ValidationException::withMessages([
                'import_file' => 'Preview masih memiliki kesalahan dan tidak dapat diimpor.',
            ]);
        }

        return $payload;
    }

    private function previewPath(string $token): string
    {
        return 'usage-import-previews/'.auth()->id().'/'.$token.'.json';
    }

    private function ensurePermission(): void
    {
        abort_unless(auth()->user()?->loadMissing('role')->hasPermission('usage.manage'), 403);
    }
}
