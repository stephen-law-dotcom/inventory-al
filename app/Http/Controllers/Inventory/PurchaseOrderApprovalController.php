<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Models\Camp;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Services\AuditLogger;
use App\Services\PurchaseOrderWorkflowService;
use App\Services\PurchaseRequestWorkflowService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PurchaseOrderApprovalController extends Controller
{
    public function __construct(
        private readonly PurchaseOrderWorkflowService $purchaseOrderWorkflow,
        private readonly PurchaseRequestWorkflowService $purchaseRequestWorkflow,
    ) {}

    /**
     * Mengunci alokasi draft dan mengajukan PO kepada Kepala Divisi Purchasing.
     */
    public function proposePurchaseOrder(PurchaseOrder $purchaseOrder)
    {
        $this->ensurePermission('purchase_orders.manage');
        $purchaseOrder->loadMissing('purchaseRequest.camp');
        $this->ensureCanAccessCamp($purchaseOrder->purchaseRequest->camp);

        $purchaseOrder = DB::transaction(function () use ($purchaseOrder) {
            $lockedPurchaseOrder = PurchaseOrder::lockForUpdate()->findOrFail($purchaseOrder->id);
            if ($lockedPurchaseOrder->status !== 'draft' || $lockedPurchaseOrder->proposed_by) {
                return null;
            }

            $this->purchaseOrderWorkflow->finalizeDraftAllocations($lockedPurchaseOrder);
            $this->validatePurchaseOrderIntegrity($lockedPurchaseOrder->refresh());
            $lockedPurchaseOrder->update([
                'proposed_by' => auth()->id(),
                'proposed_at' => now(),
                'rejected_by' => null,
                'rejected_at' => null,
                'rejection_stage' => null,
                'rejection_note' => null,
            ]);

            $this->purchaseRequestWorkflow->syncAfterPurchaseOrderStatusChange(
                $lockedPurchaseOrder->purchaseRequest()->firstOrFail()
            );

            return $lockedPurchaseOrder->refresh();
        });

        if (! $purchaseOrder) {
            return back()->with('error', 'PO ini sudah diajukan atau tidak lagi berstatus draft.');
        }
        AuditLogger::log('purchase_order.proposed', 'Purchase order diajukan untuk approval.', $purchaseOrder);

        return back()->with('success', 'PO diajukan kepada Kepala Divisi Purchasing untuk diperiksa.');
    }

    /**
     * Mencatat pemeriksaan Kepala Purchasing dan menentukan kebutuhan approval Direktur.
     */
    public function checkPurchaseOrder(Request $request, PurchaseOrder $purchaseOrder)
    {
        $this->ensurePermission('purchase_orders.check');
        $purchaseOrder->loadMissing('purchaseRequest.camp');
        $this->ensureCanAccessCamp($purchaseOrder->purchaseRequest->camp);
        $data = $this->approvalQuantityData($request);

        $result = DB::transaction(function () use ($purchaseOrder, $data) {
            $lockedPurchaseOrder = PurchaseOrder::lockForUpdate()->findOrFail($purchaseOrder->id);
            if ($lockedPurchaseOrder->status !== 'draft'
                || ! $lockedPurchaseOrder->proposed_by
                || $lockedPurchaseOrder->checked_by) {
                return null;
            }

            $this->validatePurchaseOrderIntegrity($lockedPurchaseOrder);
            $quantityChanges = $this->applyApprovalQuantityChanges($lockedPurchaseOrder, $data);
            $approvalAmountIdr = $this->purchaseOrderApprovalAmountIdr($lockedPurchaseOrder);
            $requiresMainDirector = $approvalAmountIdr > $this->purchaseOrderDirectorThresholdIdr();
            $lockedPurchaseOrder->update([
                'checked_by' => auth()->id(),
                'checked_at' => now(),
                'ppic_reviewed_by' => null,
                'ppic_reviewed_at' => null,
                'approved_by' => null,
                'approved_at' => null,
                'approval_amount_idr' => $approvalAmountIdr,
                'requires_main_director_approval' => $requiresMainDirector,
            ]);

            return [$lockedPurchaseOrder->refresh(), $quantityChanges];
        });

        if (! $result) {
            return back()->with('error', 'PO belum diajukan atau sudah diperiksa pengguna lain.');
        }

        [$purchaseOrder, $quantityChanges] = $result;
        $this->logApprovalQuantityChanges($purchaseOrder, $quantityChanges, $data['quantity_change_reason'] ?? null);

        AuditLogger::log('purchase_order.checked', 'Purchase order diperiksa Kepala Divisi Purchasing.', $purchaseOrder);

        return back()->with('success', 'PO diperiksa dan diteruskan ke PPIC untuk review jalur persetujuan.');
    }

    /**
     * Memberikan approval delegasi atau meneruskan PO di atas batas kepada Direktur.
     */
    public function reviewPurchaseOrderByPpic(Request $request, PurchaseOrder $purchaseOrder)
    {
        $this->ensurePermission('purchase_orders.ppic_review');
        $purchaseOrder->loadMissing('purchaseRequest.camp');
        $this->ensureCanAccessCamp($purchaseOrder->purchaseRequest->camp);
        $data = $this->approvalQuantityData($request);

        $result = DB::transaction(function () use ($purchaseOrder, $data) {
            $lockedPurchaseOrder = PurchaseOrder::lockForUpdate()->findOrFail($purchaseOrder->id);
            if ($lockedPurchaseOrder->status !== 'draft'
                || ! $lockedPurchaseOrder->checked_by
                || $lockedPurchaseOrder->ppic_reviewed_by
                || $lockedPurchaseOrder->approved_by) {
                return null;
            }

            $this->validatePurchaseOrderIntegrity($lockedPurchaseOrder);
            $quantityChanges = $this->applyApprovalQuantityChanges($lockedPurchaseOrder, $data);
            $approvalAmountIdr = $this->purchaseOrderApprovalAmountIdr($lockedPurchaseOrder);
            $requiresMainDirector = $approvalAmountIdr > $this->purchaseOrderDirectorThresholdIdr();
            $isDelegatedApproval = ! $requiresMainDirector;
            $lockedPurchaseOrder->update([
                'ppic_reviewed_by' => auth()->id(),
                'ppic_reviewed_at' => now(),
                'approved_by' => $isDelegatedApproval ? auth()->id() : null,
                'approved_at' => $isDelegatedApproval ? now() : null,
                'approval_amount_idr' => $approvalAmountIdr,
                'requires_main_director_approval' => $requiresMainDirector,
            ]);

            return [$lockedPurchaseOrder->refresh(), $isDelegatedApproval, $quantityChanges];
        });

        if (! $result) {
            return back()->with('error', 'PO belum diperiksa Kepala Purchasing atau sudah direview pengguna lain.');
        }

        [$purchaseOrder, $isDelegatedApproval, $quantityChanges] = $result;
        $this->logApprovalQuantityChanges($purchaseOrder, $quantityChanges, $data['quantity_change_reason'] ?? null);
        if ($isDelegatedApproval) {
            AuditLogger::log('purchase_order.approved_delegated', 'Purchase order disetujui PPIC berdasarkan delegasi sampai Rp10 juta.', $purchaseOrder);

            return back()->with('success', 'PO disetujui PPIC berdasarkan delegasi dan siap diterbitkan.');
        }

        AuditLogger::log('purchase_order.ppic_reviewed', 'Purchase order di atas Rp10 juta telah direview PPIC dan diteruskan ke Direktur Utama.', $purchaseOrder);

        return back()->with('success', 'Review PPIC selesai. PO diteruskan ke Direktur Utama.');
    }

    /**
     * Menyelesaikan approval final untuk PO yang wajib disetujui Direktur Utama.
     */
    public function approvePurchaseOrder(Request $request, PurchaseOrder $purchaseOrder)
    {
        $this->ensurePermission('purchase_orders.approve');
        if (! $this->isMainDirector(auth()->user())) {
            return back()->with('error', 'Persetujuan PO di atas Rp10 juta hanya dapat dilakukan oleh role yang memiliki izin approval PO.');
        }
        $purchaseOrder->loadMissing('purchaseRequest.camp');
        $this->ensureCanAccessCamp($purchaseOrder->purchaseRequest->camp);
        $data = $this->approvalQuantityData($request);

        $result = DB::transaction(function () use ($purchaseOrder, $data) {
            $lockedPurchaseOrder = PurchaseOrder::lockForUpdate()->findOrFail($purchaseOrder->id);
            if ($lockedPurchaseOrder->status !== 'draft'
                || ! $lockedPurchaseOrder->checked_by
                || ! $lockedPurchaseOrder->requires_main_director_approval
                || ! $lockedPurchaseOrder->ppic_reviewed_by
                || $lockedPurchaseOrder->approved_by) {
                return null;
            }

            $this->validatePurchaseOrderIntegrity($lockedPurchaseOrder);
            $quantityChanges = $this->applyApprovalQuantityChanges($lockedPurchaseOrder, $data);
            $approvalAmountIdr = $this->purchaseOrderApprovalAmountIdr($lockedPurchaseOrder);
            $lockedPurchaseOrder->update([
                'approved_by' => auth()->id(),
                'approved_at' => now(),
                'approval_amount_idr' => $approvalAmountIdr,
            ]);

            return [$lockedPurchaseOrder->refresh(), $quantityChanges];
        });

        if (! $result) {
            return back()->with('error', 'PO belum selesai direview PPIC, tidak memerlukan Direktur Utama, atau sudah disetujui pengguna lain.');
        }

        [$purchaseOrder, $quantityChanges] = $result;
        $this->logApprovalQuantityChanges($purchaseOrder, $quantityChanges, $data['quantity_change_reason'] ?? null);

        AuditLogger::log(
            'purchase_order.approved',
            'Purchase order di atas Rp10 juta disetujui '.auth()->user()->name.' sebagai Direktur Utama.',
            $purchaseOrder
        );

        return back()->with('success', 'PO disetujui Direktur Utama dan siap diterbitkan.');
    }

    /**
     * Mengembalikan PO ke draft untuk revisi tanpa menghentikan proses pengadaan.
     */
    public function rejectPurchaseOrder(Request $request, PurchaseOrder $purchaseOrder)
    {
        $purchaseOrder->loadMissing('purchaseRequest.camp');
        $this->ensureCanAccessCamp($purchaseOrder->purchaseRequest->camp);

        $data = $this->rejectionData($request);

        $user = auth()->user();
        $result = DB::transaction(function () use ($purchaseOrder, $user, $data) {
            $lockedPurchaseOrder = PurchaseOrder::lockForUpdate()->findOrFail($purchaseOrder->id);
            $stage = $this->purchaseOrderRejectionStage($lockedPurchaseOrder, $user);
            if (! $stage || $stage !== $data['expected_stage']) {
                return null;
            }

            $lockedPurchaseOrder->update([
                'proposed_by' => null,
                'proposed_at' => null,
                'checked_by' => null,
                'checked_at' => null,
                'ppic_reviewed_by' => null,
                'ppic_reviewed_at' => null,
                'approved_by' => null,
                'approved_at' => null,
                'approval_amount_idr' => null,
                'requires_main_director_approval' => false,
                'rejected_by' => $user->id,
                'rejected_at' => now(),
                'rejection_stage' => $stage,
                'rejection_note' => $data['rejection_note'],
            ]);

            return [$lockedPurchaseOrder->refresh(), $stage];
        });

        if (! $result) {
            return back()->with('error', 'PO tidak berada pada tahap yang dapat Anda reject.');
        }

        [$purchaseOrder, $stage] = $result;

        $stageLabel = match ($stage) {
            'main_director' => 'Direktur Utama',
            'ppic' => 'PPIC',
            default => 'Kepala Divisi Purchasing',
        };

        AuditLogger::log('purchase_order.returned', 'Purchase order dikembalikan untuk revisi oleh '.$stageLabel.': '.$data['rejection_note'], $purchaseOrder, [
            'stage' => $stage,
            'rejection_note' => $data['rejection_note'],
        ]);

        return redirect()->route('purchase-orders.review', $purchaseOrder)->with('error', 'PO direject dan dikembalikan menjadi draft untuk diperbaiki.');
    }

    /**
     * Menolak PO secara permanen dan memindahkannya ke riwayat transaksi.
     */
    public function declinePurchaseOrder(Request $request, PurchaseOrder $purchaseOrder)
    {
        $purchaseOrder->loadMissing('purchaseRequest.camp');
        $this->ensureCanAccessCamp($purchaseOrder->purchaseRequest->camp);

        $data = $this->rejectionData($request);

        $user = auth()->user();
        $result = DB::transaction(function () use ($purchaseOrder, $user, $data) {
            $lockedPurchaseOrder = PurchaseOrder::with('purchaseRequest')
                ->lockForUpdate()
                ->findOrFail($purchaseOrder->id);
            $stage = $this->purchaseOrderRejectionStage($lockedPurchaseOrder, $user);
            if (! $stage || $stage !== $data['expected_stage']) {
                return null;
            }

            $lockedPurchaseOrder->update([
                'status' => 'rejected',
                'approved_by' => null,
                'approved_at' => null,
                'rejected_by' => $user->id,
                'rejected_at' => now(),
                'rejection_stage' => $stage,
                'rejection_note' => $data['rejection_note'],
            ]);
            $this->syncPurchaseRequestAfterPurchaseOrderStatusChange($lockedPurchaseOrder->purchaseRequest);

            return [$lockedPurchaseOrder->refresh(), $stage];
        });

        if (! $result) {
            return back()->with('error', 'PO tidak berada pada tahap yang dapat Anda tolak.');
        }

        [$purchaseOrder, $stage] = $result;

        $stageLabel = match ($stage) {
            'main_director' => 'Direktur Utama',
            'ppic' => 'PPIC',
            default => 'Kepala Divisi Purchasing',
        };

        AuditLogger::log('purchase_order.rejected', 'Purchase order ditolak oleh '.$stageLabel.': '.$data['rejection_note'], $purchaseOrder, [
            'stage' => $stage,
            'rejection_note' => $data['rejection_note'],
        ]);

        return redirect()->route('purchase-orders', [
            'tab' => 'history',
            'company_id' => $purchaseOrder->purchaseRequest->camp->company_id,
        ])->with('success', 'PO ditolak. Proses pengadaan dihentikan dan dipindahkan ke history.');
    }

    private function validatePurchaseOrderIntegrity(PurchaseOrder $purchaseOrder): void
    {
        $this->purchaseOrderWorkflow->validateIntegrity($purchaseOrder);
    }

    /**
     * Memvalidasi perubahan quantity dan alasan yang dikirim pada tahap approval.
     */
    private function approvalQuantityData(Request $request): array
    {
        return $request->validate([
            'quantities' => ['nullable', 'array'],
            'quantities.*' => ['required', 'integer', 'min:1'],
            'quantity_change_reason' => ['nullable', 'string', 'max:2000'],
        ]);
    }

    /** Memastikan keputusan reject masih berasal dari tahap yang sedang dikunci. */
    private function rejectionData(Request $request): array
    {
        return $request->validate([
            'expected_stage' => ['required', Rule::in(['head_purchasing', 'ppic', 'main_director'])],
            'rejection_note' => ['required', 'string', 'min:3', 'max:2000'],
        ]);
    }

    /**
     * Menerapkan perubahan quantity lalu menyinkronkan kembali status Order Request.
     */
    private function applyApprovalQuantityChanges(PurchaseOrder $purchaseOrder, array $data): array
    {
        $changes = $this->purchaseOrderWorkflow->applyApprovalQuantityAdjustments(
            $purchaseOrder,
            $data['quantities'] ?? [],
            $data['quantity_change_reason'] ?? null
        );

        if ($changes !== []) {
            $this->purchaseRequestWorkflow->syncAfterPurchaseOrderStatusChange(
                $purchaseOrder->purchaseRequest()->firstOrFail()
            );
            $this->validatePurchaseOrderIntegrity($purchaseOrder->refresh());
        }

        return $changes;
    }

    /**
     * Mencatat audit ketika quantity PO diubah oleh pemeriksa atau approver.
     */
    private function logApprovalQuantityChanges(PurchaseOrder $purchaseOrder, array $changes, ?string $reason): void
    {
        if ($changes === []) {
            return;
        }

        AuditLogger::log(
            'purchase_order.quantity_adjusted_during_approval',
            'Kuantitas purchase order disesuaikan saat approval.',
            $purchaseOrder,
            ['changes' => $changes, 'reason' => trim((string) $reason)]
        );
    }

    /**
     * Menentukan tahap penolakan berdasarkan posisi workflow dan permission pengguna.
     */
    private function purchaseOrderRejectionStage(PurchaseOrder $purchaseOrder, $user): ?string
    {
        return match (true) {
            $purchaseOrder->status === 'draft'
                && $purchaseOrder->proposed_by
                && ! $purchaseOrder->checked_by
                && $user?->hasPermission('purchase_orders.check') => 'head_purchasing',
            $purchaseOrder->status === 'draft'
                && $purchaseOrder->checked_by
                && ! $purchaseOrder->ppic_reviewed_by
                && ! $purchaseOrder->approved_by
                && $user?->hasPermission('purchase_orders.ppic_review') => 'ppic',
            $purchaseOrder->status === 'draft'
                && $purchaseOrder->checked_by
                && $purchaseOrder->requires_main_director_approval
                && $purchaseOrder->ppic_reviewed_by
                && ! $purchaseOrder->approved_by
                && $user?->hasPermission('purchase_orders.approve')
                && $this->isMainDirector($user) => 'main_director',
            default => null,
        };
    }

    /**
     * Menghitung nilai kumulatif semua PO aktif dari OR yang sama dalam rupiah.
     */
    private function purchaseOrderApprovalAmountIdr(PurchaseOrder $purchaseOrder): float
    {
        return round((float) PurchaseOrder::query()
            ->where('purchase_request_id', $purchaseOrder->purchase_request_id)
            ->where('status', '!=', 'rejected')
            ->lockForUpdate()
            ->get(['grand_total', 'exchange_rate'])
            ->sum(fn (PurchaseOrder $order) => $order->grandTotalIdr()), 2);
    }

    /**
     * Mengambil batas nilai PO yang memerlukan approval Direktur dari konfigurasi.
     */
    private function purchaseOrderDirectorThresholdIdr(): float
    {
        return (float) config('procurement.purchase_order_director_threshold_idr', 10000000);
    }

    private function isMainDirector($user): bool
    {
        return $user?->hasPermission('purchase_orders.approve') ?? false;
    }

    private function syncPurchaseRequestAfterPurchaseOrderStatusChange(PurchaseRequest $purchaseRequest): void
    {
        $this->purchaseRequestWorkflow->syncAfterPurchaseOrderStatusChange($purchaseRequest);
    }

    private function ensurePermission(string $permission): void
    {
        abort_unless(auth()->user()?->loadMissing('role')->hasPermission($permission), 403);
    }

    private function ensureCanAccessCamp(?Camp $camp): void
    {
        abort_unless($camp && auth()->user()?->loadMissing('role')->canAccessCamp($camp->id, $camp->company_id), 403);
    }
}
