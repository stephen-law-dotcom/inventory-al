@extends('layouts.inventory')

@section('content')
    @php
        $summary = $preview['summary'];
        $isOperational = $preview['mode'] === \App\Models\UsageImportBatch::MODE_OPERATIONAL;
    @endphp

    <div class="stack">
        <section>
            <div class="row">
                <div>
                    <h2>Preview Import Pemakaian</h2>
                    <p class="muted">Periksa hasil pembacaan file sebelum data disimpan.</p>
                </div>
                <a class="button ghost" href="{{ route('usage') }}">Kembali</a>
            </div>

            <div class="grid">
                <div class="card stat"><span>Mode</span><strong>{{ $isOperational ? 'Operasional' : 'Histori' }}</strong><span>{{ $isOperational ? 'Stok akan berkurang' : 'Stok tidak berubah' }}</span></div>
                <div class="card stat"><span>Periode</span><strong>{{ $preview['period'] }}</strong><span>{{ $summary['date_from'] ?: '-' }} s.d. {{ $summary['date_to'] ?: '-' }}</span></div>
                <div class="card stat"><span>Baris valid</span><strong>{{ number_format($summary['valid_rows'], 0, ',', '.') }}</strong><span>Dari {{ number_format($summary['source_rows'], 0, ',', '.') }} baris sumber</span></div>
                <div class="card stat"><span>Barang / Unit</span><strong>{{ $summary['item_count'] }} / {{ $summary['unit_count'] }}</strong><span>Total qty {{ number_format($summary['total_quantity'], 2, ',', '.') }}</span></div>
            </div>

            @if ($isOperational)
                <div class="notice">Mode operasional dipilih. Saat dikonfirmasi, stok camp akan langsung berkurang dan pergerakan stok akan dibuat.</div>
            @else
                <div class="notice">Mode histori dipilih. Data masuk ke riwayat pemakaian dan perhitungan metode, tetapi saldo stok tidak berubah.</div>
            @endif
        </section>

        @if ($preview['errors'] !== [])
            <section>
                <h2>Kesalahan File</h2>
                <div class="notice error">Import belum dapat dilanjutkan. Perbaiki baris berikut pada Excel, lalu unggah ulang.</div>
                <div class="table-scroll-shell">
                    <table>
                        <thead><tr><th>Baris Excel</th><th>Masalah</th></tr></thead>
                        <tbody>
                            @foreach ($preview['errors'] as $error)
                                <tr><td>{{ $error['row'] ?: 'Umum' }}</td><td>{{ $error['message'] }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="actions"><a class="button" href="{{ route('usage') }}">Perbaiki dan Unggah Ulang</a></div>
            </section>
        @else
            <section>
                <h2>Data yang Akan Disimpan</h2>
                <div class="table-scroll-shell">
                    <table>
                        <thead><tr><th>Baris</th><th>Tanggal</th><th>Camp</th><th>Unit</th><th>Barang</th><th>Tipe</th><th>Qty</th><th>Referensi</th></tr></thead>
                        <tbody>
                            @foreach (collect($preview['rows'])->take(200) as $row)
                                <tr>
                                    <td>{{ $row['source_row'] }}</td>
                                    <td>{{ \Illuminate\Support\Carbon::parse($row['used_at'])->format('d M Y') }}</td>
                                    <td>{{ $row['camp_code'] }}<br><small>{{ $row['camp_name'] }}</small></td>
                                    <td>{{ $row['unit_code'] }}<br><small>{{ $row['unit_name'] }}</small></td>
                                    <td><strong>{{ $row['item_name'] }}</strong><br><small>{{ $row['item_sku'] }}</small></td>
                                    <td>{{ strtoupper($row['usage_type']) }}</td>
                                    <td>{{ number_format($row['quantity'], 2, ',', '.') }} {{ $row['uom'] }}</td>
                                    <td>{{ $row['reference_number'] ?: '-' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if ($summary['valid_rows'] > 200)
                    <p class="muted">Preview menampilkan 200 baris pertama dari {{ number_format($summary['valid_rows'], 0, ',', '.') }} baris.</p>
                @endif
                <div class="actions">
                    <form method="post" action="{{ route('usage-import.confirm') }}" data-confirm="Import {{ $summary['valid_rows'] }} baris pemakaian sekarang?">
                        @csrf
                        <input type="hidden" name="token" value="{{ $token }}">
                        <button>Konfirmasi Import</button>
                    </form>
                    <form method="post" action="{{ route('usage-import.cancel') }}">
                        @csrf
                        <input type="hidden" name="token" value="{{ $token }}">
                        <button class="ghost">Batalkan</button>
                    </form>
                </div>
            </section>
        @endif
    </div>
@endsection
