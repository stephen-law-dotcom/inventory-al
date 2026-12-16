<?php

namespace App\Services;

use App\Models\Camp;
use App\Models\CampStock;
use App\Models\InventoryItem;
use App\Models\Unit;
use App\Models\UsageImportBatch;
use App\Models\UsageLog;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\NamedRange;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;

class UsageImportService
{
    private const TYPES = ['sparepart', 'solar', 'oli', 'bbm'];

    /**
     * Memvalidasi setiap baris, akses camp, periode, master, dan duplikasi data.
     */
    public function preview(Collection $sourceRows, string $mode, string $period, User $user): array
    {
        $rows = $sourceRows
            ->map(fn ($row) => collect($row)->map(fn ($value) => is_string($value) ? trim($value) : $value)->all())
            ->filter(fn (array $row) => collect($row)->contains(fn ($value) => filled($value)))
            ->values();

        if ($rows->isEmpty()) {
            throw ValidationException::withMessages(['import_file' => 'File import tidak memiliki baris data.']);
        }
        if ($rows->count() > 5000) {
            throw ValidationException::withMessages(['import_file' => 'Maksimal 5.000 baris dalam satu kali import.']);
        }

        $user->loadMissing('role');
        $camps = Camp::with('company')->get()->keyBy(fn ($camp) => strtoupper(trim((string) $camp->code)));
        $units = Unit::with('camp.company')->get()->keyBy(fn ($unit) => strtoupper(trim((string) $unit->code)));
        $items = InventoryItem::get()->keyBy(fn ($item) => strtoupper(trim((string) $item->sku)));
        $normalized = collect();
        $errors = collect();

        foreach ($rows as $index => $row) {
            $rowNumber = $index + 2;
            $rowErrors = [];
            $date = $this->parseDate($row['tanggal'] ?? null);
            $camp = $camps->get(strtoupper(trim((string) ($row['kode_camp'] ?? ''))));
            $unit = $units->get(strtoupper(trim((string) ($row['kode_unit'] ?? ''))));
            $item = $items->get(strtoupper(trim((string) ($row['sku_barang'] ?? ''))));
            $type = strtolower(trim((string) ($row['jenis_pemakaian'] ?? '')));
            $quantity = $this->numeric($row['jumlah'] ?? null);
            $meterReading = $this->numeric($row['meter_reading'] ?? null, true);

            if (! $date) {
                $rowErrors[] = 'Tanggal wajib valid dengan format YYYY-MM-DD.';
            } elseif ($date->format('Y-m') !== $period) {
                $rowErrors[] = 'Tanggal harus berada pada periode '.$period.'.';
            } elseif ($mode === UsageImportBatch::MODE_OPERATIONAL && $date->isAfter(now()->endOfDay())) {
                $rowErrors[] = 'Tanggal transaksi operasional tidak boleh melewati hari ini.';
            }
            if (! $camp) {
                $rowErrors[] = 'Kode camp tidak ditemukan.';
            }
            if (! $unit) {
                $rowErrors[] = 'Kode unit tidak ditemukan.';
            } elseif (! $unit->camp_id) {
                $rowErrors[] = 'Unit belum terhubung dengan camp.';
            } elseif ($camp && (int) $unit->camp_id !== (int) $camp->id) {
                $rowErrors[] = 'Unit tidak terdaftar pada camp yang dipilih.';
            }
            if ($camp && ! $user->canAccessCamp($camp->id, $camp->company_id)) {
                $rowErrors[] = 'Anda tidak memiliki akses ke camp ini.';
            }
            if (! $item) {
                $rowErrors[] = 'SKU barang tidak ditemukan.';
            }
            if (! in_array($type, self::TYPES, true)) {
                $rowErrors[] = 'Jenis pemakaian harus sparepart, solar, oli, atau bbm.';
            }
            if ($quantity === null || $quantity <= 0) {
                $rowErrors[] = 'Jumlah harus berupa angka lebih dari 0.';
            } elseif ($type === 'sparepart' && floor($quantity) !== $quantity) {
                $rowErrors[] = 'Jumlah sparepart harus bilangan bulat.';
            }
            if (($row['meter_reading'] ?? null) !== null && ($row['meter_reading'] ?? '') !== '' && ($meterReading === null || $meterReading < 0)) {
                $rowErrors[] = 'Meter reading harus berupa angka nol atau lebih.';
            }

            foreach ([
                'shift' => 50,
                'nomor_referensi' => 100,
                'mekanik_operator' => 255,
                'lokasi' => 255,
            ] as $field => $maximum) {
                if (mb_strlen(trim((string) ($row[$field] ?? ''))) > $maximum) {
                    $rowErrors[] = str_replace('_', ' ', ucfirst($field)).' maksimal '.$maximum.' karakter.';
                }
            }

            if ($rowErrors !== []) {
                foreach ($rowErrors as $message) {
                    $errors->push(['row' => $rowNumber, 'message' => $message]);
                }

                continue;
            }

            $normalized->push([
                'source_row' => $rowNumber,
                'used_at' => $date->toDateString(),
                'camp_id' => $camp->id,
                'camp_code' => $camp->code,
                'camp_name' => $camp->name,
                'unit_id' => $unit->id,
                'unit_code' => $unit->code,
                'unit_name' => $unit->name,
                'inventory_item_id' => $item->id,
                'item_sku' => $item->sku,
                'item_name' => $item->name,
                'usage_type' => $type,
                'quantity' => round($quantity, 2),
                'uom' => $item->uom,
                'shift' => $this->text($row['shift'] ?? null),
                'meter_reading' => $meterReading,
                'reference_number' => $this->text($row['nomor_referensi'] ?? null),
                'mechanic_or_operator' => $this->text($row['mekanik_operator'] ?? null),
                'location' => $this->text($row['lokasi'] ?? null),
                'notes' => $this->text($row['catatan'] ?? null),
            ]);
        }

        if ($mode === UsageImportBatch::MODE_OPERATIONAL && $errors->isEmpty()) {
            $this->validateAvailableStock($normalized, $errors);
        }

        $checksum = $this->checksum($normalized);
        $duplicate = UsageImportBatch::where('checksum', $checksum)->exists();
        if ($duplicate) {
            $errors->push(['row' => null, 'message' => 'Data yang sama sudah pernah diimpor.']);
        }

        return [
            'mode' => $mode,
            'period' => $period,
            'rows' => $normalized->all(),
            'errors' => $errors->all(),
            'checksum' => $checksum,
            'summary' => [
                'source_rows' => $rows->count(),
                'valid_rows' => $normalized->count(),
                'item_count' => $normalized->pluck('inventory_item_id')->unique()->count(),
                'unit_count' => $normalized->pluck('unit_id')->unique()->count(),
                'total_quantity' => round((float) $normalized->sum('quantity'), 2),
                'date_from' => $normalized->min('used_at'),
                'date_to' => $normalized->max('used_at'),
            ],
        ];
    }

    /**
     * Menyimpan batch dan mengurangi stok hanya untuk mode operasional.
     */
    public function import(array $payload, User $user): UsageImportBatch
    {
        $mode = (string) ($payload['mode'] ?? '');
        $period = (string) ($payload['period'] ?? '');
        $rows = collect($payload['rows'] ?? []);
        $checksum = (string) ($payload['checksum'] ?? '');

        if (! in_array($mode, [UsageImportBatch::MODE_OPERATIONAL, UsageImportBatch::MODE_HISTORY], true) || ! preg_match('/^\d{4}-\d{2}$/', $period) || $rows->isEmpty()) {
            throw ValidationException::withMessages(['import_file' => 'Preview import tidak valid atau sudah kedaluwarsa.']);
        }

        if (! hash_equals($checksum, $this->checksum($rows))) {
            throw ValidationException::withMessages(['import_file' => 'Isi preview import berubah. Unggah ulang file.']);
        }

        $batch = DB::transaction(function () use ($payload, $user, $mode, $period, $rows, $checksum) {
            if (UsageImportBatch::where('checksum', $checksum)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['import_file' => 'Data yang sama sudah pernah diimpor.']);
            }

            $batch = UsageImportBatch::create([
                'user_id' => $user->id,
                'mode' => $mode,
                'period' => $period,
                'original_name' => mb_substr((string) ($payload['original_name'] ?? 'import.xlsx'), 0, 255),
                'checksum' => $checksum,
            ]);

            foreach ($rows as $row) {
                $unit = Unit::with('camp')->findOrFail($row['unit_id']);
                $item = InventoryItem::findOrFail($row['inventory_item_id']);
                abort_unless($unit->camp && $user->loadMissing('role')->canAccessCamp($unit->camp_id, $unit->camp->company_id), 403);
                if ((int) $unit->camp_id !== (int) $row['camp_id'] || CarbonImmutable::parse($row['used_at'])->format('Y-m') !== $period) {
                    throw ValidationException::withMessages(['import_file' => 'Master atau periode berubah setelah preview. Unggah ulang file.']);
                }

                $usageLog = UsageLog::create([
                    'usage_import_batch_id' => $batch->id,
                    'import_row_number' => $row['source_row'],
                    'used_at' => $row['used_at'],
                    'unit_id' => $unit->id,
                    'inventory_item_id' => $item->id,
                    'usage_type' => $row['usage_type'],
                    'quantity' => $row['quantity'],
                    'uom' => $item->uom,
                    'location' => $row['location'],
                    'shift' => $row['shift'],
                    'meter_reading' => $row['meter_reading'],
                    'reference_number' => $row['reference_number'],
                    'mechanic_or_operator' => $row['mechanic_or_operator'],
                    'notes' => $row['notes'],
                ]);

                if ($mode === UsageImportBatch::MODE_OPERATIONAL) {
                    CampStockService::decrease(
                        $unit->camp_id,
                        $item->id,
                        (float) $row['quantity'],
                        'usage',
                        $usageLog,
                        'Import pemakaian '.$period.' / unit '.$unit->code,
                    );
                }
            }

            $batch->update([
                'row_count' => $rows->count(),
                'total_quantity' => $rows->sum('quantity'),
                'completed_at' => now(),
            ]);

            return $batch->refresh();
        });

        AuditLogger::log('usage.imported', 'Data pemakaian bulanan diimpor.', $batch, [
            'mode' => $batch->mode,
            'period' => $batch->period,
            'row_count' => $batch->row_count,
        ]);

        return $batch;
    }

    /**
     * Membuat template Excel lengkap dengan petunjuk dan referensi master.
     */
    public function template(User $user): Spreadsheet
    {
        $spreadsheet = new Spreadsheet;
        $data = $spreadsheet->getActiveSheet();
        $data->setTitle('Data Pemakaian');
        $data->fromArray([
            'tanggal', 'kode_camp', 'kode_unit', 'sku_barang', 'jenis_pemakaian', 'jumlah',
            'shift', 'meter_reading', 'nomor_referensi', 'mekanik_operator', 'lokasi', 'catatan',
        ], null, 'A1');
        $data->freezePane('A2');
        $data->setAutoFilter('A1:L501');
        $data->getStyle('A1:L1')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0F766E']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);
        foreach (['A' => 14, 'B' => 15, 'C' => 17, 'D' => 18, 'E' => 20, 'F' => 12, 'G' => 12, 'H' => 16, 'I' => 20, 'J' => 24, 'K' => 22, 'L' => 34] as $column => $width) {
            $data->getColumnDimension($column)->setWidth($width);
        }
        $data->getStyle('A2:A501')->getNumberFormat()->setFormatCode('yyyy-mm-dd');
        $data->getStyle('F2:F501')->getNumberFormat()->setFormatCode('0.00');

        $guide = $spreadsheet->createSheet();
        $guide->setTitle('Petunjuk');
        $guide->fromArray([
            ['TEMPLATE IMPORT PEMAKAIAN BULANAN'],
            ['Setiap baris harus mewakili transaksi pada tanggal sebenarnya. Jangan gabungkan total satu bulan pada satu tanggal.'],
            [],
            ['Kolom', 'Wajib', 'Keterangan'],
            ['tanggal', 'Ya', 'Format YYYY-MM-DD.'],
            ['kode_camp', 'Ya', 'Gunakan kode pada Referensi Master.'],
            ['kode_unit', 'Ya', 'Unit harus berada pada camp yang dipilih.'],
            ['sku_barang', 'Ya', 'Gunakan SKU pada Referensi Master.'],
            ['jenis_pemakaian', 'Ya', 'sparepart, solar, oli, atau bbm.'],
            ['jumlah', 'Ya', 'Lebih dari nol; sparepart harus bilangan bulat.'],
            ['shift', 'Tidak', 'Contoh Day atau Night.'],
            ['meter_reading', 'Tidak', 'HM/KM unit.'],
            ['nomor_referensi', 'Disarankan', 'WO, bon, atau form pemakaian.'],
            ['mekanik_operator', 'Tidak', 'Nama mekanik/operator.'],
            ['lokasi', 'Tidak', 'Lokasi kerja.'],
            ['catatan', 'Tidak', 'Keterangan tambahan.'],
            [],
            ['Mode operasional mengurangi stok camp. Mode histori hanya mengisi riwayat metode dan tidak mengubah stok.'],
        ], null, 'A1');
        $guide->mergeCells('A1:C1');
        $guide->mergeCells('A2:C2');
        $guide->getStyle('A1:C1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 15, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0F766E']],
        ]);
        $guide->getStyle('A4:C4')->getFont()->setBold(true);
        $guide->getColumnDimension('A')->setWidth(24);
        $guide->getColumnDimension('B')->setWidth(15);
        $guide->getColumnDimension('C')->setWidth(85);
        $guide->getStyle('A1:C20')->getAlignment()->setWrapText(true);

        $reference = $spreadsheet->createSheet();
        $reference->setTitle('Referensi Master');
        $reference->fromArray(['KODE CAMP', 'NAMA CAMP', 'PERUSAHAAN'], null, 'A1');
        $reference->fromArray(['KODE UNIT', 'NAMA UNIT', 'KODE CAMP'], null, 'E1');
        $reference->fromArray(['SKU BARANG', 'NAMA BARANG', 'SATUAN', 'KATEGORI'], null, 'I1');
        $campRow = 2;
        $user->loadMissing('role');
        $accessibleCamps = Camp::with('company')
            ->orderBy('code')
            ->get()
            ->filter(fn (Camp $camp) => $user->canAccessCamp($camp->id, $camp->company_id));
        $accessibleCampIds = $accessibleCamps->pluck('id');

        foreach ($accessibleCamps as $camp) {
            $reference->fromArray([$camp->code, $camp->name, $camp->company?->name ?? $camp->company_name], null, 'A'.$campRow++);
        }
        $unitRow = 2;
        foreach (Unit::with('camp')->whereIn('camp_id', $accessibleCampIds)->orderBy('code')->get() as $unit) {
            $reference->fromArray([$unit->code, $unit->name, $unit->camp?->code], null, 'E'.$unitRow++);
        }
        $itemRow = 2;
        foreach (InventoryItem::with('itemCategory')->orderBy('sku')->get() as $item) {
            $reference->fromArray([$item->sku, $item->name, $item->uom, $item->itemCategory?->name ?? $item->category], null, 'I'.$itemRow++);
        }
        foreach (['A1:C1', 'E1:G1', 'I1:L1'] as $range) {
            $reference->getStyle($range)->applyFromArray([
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0F766E']],
            ]);
        }
        foreach (['A' => 16, 'B' => 28, 'C' => 30, 'E' => 17, 'F' => 28, 'G' => 16, 'I' => 18, 'J' => 38, 'K' => 12, 'L' => 22] as $column => $width) {
            $reference->getColumnDimension($column)->setWidth($width);
        }

        if ($campRow > 2) {
            $spreadsheet->addNamedRange(new NamedRange('DaftarCamp', $reference, '$A$2:$A$'.($campRow - 1)));
        }
        if ($unitRow > 2) {
            $spreadsheet->addNamedRange(new NamedRange('DaftarUnit', $reference, '$E$2:$E$'.($unitRow - 1)));
        }
        if ($itemRow > 2) {
            $spreadsheet->addNamedRange(new NamedRange('DaftarBarang', $reference, '$I$2:$I$'.($itemRow - 1)));
        }

        for ($row = 2; $row <= 501; $row++) {
            foreach ([
                'B'.$row => $campRow > 2 ? '=DaftarCamp' : null,
                'C'.$row => $unitRow > 2 ? '=DaftarUnit' : null,
                'D'.$row => $itemRow > 2 ? '=DaftarBarang' : null,
                'E'.$row => '"sparepart,solar,oli,bbm"',
            ] as $cell => $formula) {
                if (! $formula) {
                    continue;
                }
                $data->getCell($cell)->getDataValidation()
                    ->setType(DataValidation::TYPE_LIST)
                    ->setErrorStyle(DataValidation::STYLE_STOP)
                    ->setAllowBlank(false)
                    ->setShowErrorMessage(true)
                    ->setShowDropDown(true)
                    ->setFormula1($formula);
            }
        }

        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }

    /**
     * Mensimulasikan pengurangan berurutan agar total impor tidak melebihi stok camp.
     */
    private function validateAvailableStock(Collection $rows, Collection $errors): void
    {
        $balances = CampStock::query()->get()->keyBy(fn ($stock) => $stock->camp_id.':'.$stock->inventory_item_id);
        $remaining = [];

        foreach ($rows as $row) {
            $key = $row['camp_id'].':'.$row['inventory_item_id'];
            $remaining[$key] ??= (float) ($balances->get($key)?->quantity ?? 0);
            if ((float) $row['quantity'] > $remaining[$key] + 0.00001) {
                $errors->push([
                    'row' => $row['source_row'],
                    'message' => 'Stok camp tidak cukup untuk '.$row['item_sku'].'. Tersedia '.number_format($remaining[$key], 2, ',', '.').' '.$row['uom'].'.',
                ]);

                continue;
            }
            $remaining[$key] -= (float) $row['quantity'];
        }
    }

    /**
     * Membaca tanggal Excel maupun beberapa format tanggal teks yang didukung.
     */
    private function parseDate(mixed $value): ?CarbonImmutable
    {
        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->startOfDay();
        }
        if (is_numeric($value) && (float) $value > 0) {
            try {
                return CarbonImmutable::instance(ExcelDate::excelToDateTimeObject((float) $value))->startOfDay();
            } catch (\Throwable) {
                return null;
            }
        }
        $value = trim((string) $value);
        foreach (['Y-m-d', 'd/m/Y', 'd-m-Y'] as $format) {
            $date = \DateTimeImmutable::createFromFormat('!'.$format, $value);
            $errors = \DateTimeImmutable::getLastErrors();
            if ($date && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return CarbonImmutable::instance($date);
            }
        }

        return null;
    }

    private function numeric(mixed $value, bool $nullable = false): ?float
    {
        if ($nullable && ($value === null || $value === '')) {
            return null;
        }
        if (is_string($value) && str_contains($value, ',') && ! str_contains($value, '.')) {
            $value = str_replace(',', '.', $value);
        }

        return is_numeric($value) ? (float) $value : null;
    }

    private function text(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));

        return $value === '' ? null : $value;
    }

    /**
     * Membuat identitas isi impor untuk mencegah file yang sama diproses ulang.
     */
    private function checksum(Collection $rows): string
    {
        $normalized = $rows
            ->map(fn (array $row) => collect($row)->except(['source_row', 'camp_name', 'unit_name', 'item_name'])->all())
            ->sortBy(fn (array $row) => json_encode($row, JSON_THROW_ON_ERROR))
            ->values()
            ->all();

        return hash('sha256', json_encode($normalized, JSON_THROW_ON_ERROR));
    }
}
