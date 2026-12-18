<?php

/**
 * Pulihkan Master PO MPO.VJ.12.26 (VOOJAH) yang terhapus 17-18 Des 2026, persis dari PDF
 * MASTER-PO-MPO.VJ.12.26.pdf. Jalankan SEKALI di server:
 *   php artisan tinker scripts/restore-mpo-vj-12-26.php
 *
 * Aman diulang: berhenti tanpa mengubah apa pun bila batch/PO-nya sudah ada, bila ada artikel
 * yang tak ditemukan, atau bila ada invoice cash VOOJAH yatim (tanda batch dulu SUDAH disetujui —
 * kasus itu perlu ditangani manual supaya tagihan tidak terbit dua kali).
 */

use App\Enums\BatchStatus;
use App\Models\AuditLog;
use App\Models\Batch;
use App\Models\Brand;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\User;
use Illuminate\Support\Facades\DB;

$NOMOR = 'MPO.VJ.12.26';
$QTY = ['S' => 3, 'M' => 12, 'L' => 17, 'XL' => 13, 'XXL' => 5];

$umum = [
    'jenis_bahan' => 'SUPERSOFT COT 24S', 'supp_bahan' => 'NIRWANA', 'warna_bahan' => 'BLACK NT',
    'cat_sablon' => 'DISCHARGE/PLASCHARGE', 'finishing' => 'PRESS', 'ukuran_rib' => '2CM', 'ukuran_rib_lengan' => null,
    'desain_depan' => null, 'desain_belakang' => null, 'desain_lengan' => null,
    'label_leher' => true, 'label_bawah' => false, 'slip_label' => true, 'aksesoris' => true,
    'care_label' => true, 'hangtag' => true, 'plastik' => true, 'note' => null,
];

$daftar = [
    ['01', 'VOO-MARSTAT', ['patrun' => 'REGULER VOOJAH', 'desain_depan' => '23 X 37 CM']],
    ['02', 'VOODOOD', ['patrun' => 'REGULER VOOJAH', 'cat_sablon' => 'PLASTISOL', 'desain_depan' => '10 x 4 CM', 'desain_belakang' => '6 x 45 CM']],
    ['03', 'VOOLOW', ['patrun' => 'REGULER VOOJAH', 'desain_depan' => '15 x 38 CM', 'desain_belakang' => '26 x 24 cm']],
    ['04', 'VOOBNL', ['patrun' => 'LONGSLEEVE VOOJAH', 'ukuran_rib_lengan' => '5CM', 'desain_belakang' => '20 x 5,8 CM', 'desain_lengan' => '14 x 42 CM']],
    ['05', 'VOOELE', ['patrun' => 'DL VOOJAH', 'warna_bahan' => 'WHITE BLOUSE + BLACK NT', 'desain_depan' => '25 x 25 CM', 'desain_lengan' => '20 X 6 CM', 'note' => 'Jahit kumis hitam']],
    ['06', 'VOOGRACE', ['patrun' => 'OVERSIZED VOOJAH', 'jenis_bahan' => 'COT 20S', 'warna_bahan' => 'DEEP BLUE', 'ukuran_rib' => '3CM', 'desain_depan' => '26 x 32.5 CM', 'note' => 'JAHIT KUMIS WARNA PUTIH']],
];

$stop = function (string $msg) { echo "\nBATAL: {$msg}\nTidak ada data yang diubah.\n"; };

$brand = Brand::where('nama', 'VOOJAH')->first();
if (! $brand) { $stop('brand VOOJAH tidak ditemukan.'); return; }
// Bila Master PO-nya masih ada (yang terhapus hanya PO-nya), PO diisi ke batch itu — batch tak diubah.
$batchAda = Batch::where('nomor_batch', $NOMOR)->first();
if ($batchAda) {
    if ($batchAda->brand_id !== $brand->id) { $stop("batch {$NOMOR} bukan milik VOOJAH."); return; }
    if ($batchAda->purchaseOrders()->exists()) { $stop("batch {$NOMOR} sudah berisi ".$batchAda->purchaseOrders()->count().' PO.'); return; }
    echo "Batch {$NOMOR} masih ada (id {$batchAda->id}, status {$batchAda->status->value}, {$batchAda->type_payment->value}) tapi kosong → PO diisi ke batch ini.\n";
}

$nomorPo = array_map(fn ($d) => 'PO.VJ.12.26.'.$d[0], $daftar);
if ($ada = PurchaseOrder::whereIn('nomor_po', $nomorPo)->pluck('nomor_po')->all()) { $stop('PO sudah ada: '.implode(', ', $ada)); return; }

$produk = [];
foreach ($daftar as [$no, $sku]) {
    $p = Product::with('category')->where('brand_id', $brand->id)->where('sku_induk', $sku)->first();
    if (! $p) { $stop("artikel VOOJAH dengan SKU induk {$sku} tidak ditemukan."); return; }
    $produk[$sku] = $p;
}

if (! $batchAda) {
$yatim = Invoice::where('brand_id', $brand->id)->where('jenis', 'cash')->whereNull('batch_id')->get();
if ($yatim->isNotEmpty()) {
    $stop('ada invoice cash VOOJAH tanpa batch ('.$yatim->pluck('nomor')->implode(', ').') — batch dulu sudah disetujui. Kirim output ini ke Claude.');
    return;
}

// Siapa pembuat & status terakhir — dari audit log batch yang terhapus.
$jejak = AuditLog::where('auditable_type', 'Batch')->where('label', 'Batch '.$NOMOR)->orderBy('id')->get();
$dibuat = $jejak->firstWhere('event', 'created');
$pembuat = $dibuat?->user_id ? User::find($dibuat->user_id) : null;
$statusLama = null;
foreach ($jejak as $j) {
    if ($j->event === 'updated' && isset($j->changes['status'])) { $statusLama = $j->changes['status'][1]; }
}
$olehAdmin = ($dibuat?->user_role === '420f');
$status = $olehAdmin ? BatchStatus::Aktif : BatchStatus::Menunggu;

echo "Jejak audit batch lama:\n";
foreach ($jejak as $j) { echo "  {$j->created_at}  {$j->event}  oleh {$j->user_name} ({$j->user_role}) ".json_encode($j->changes)."\n"; }
if ($statusLama && $statusLama !== $status->value) {
    $stop("status terakhir batch lama '{$statusLama}' berbeda dari yang akan dibuat ('{$status->value}'). Kirim output ini ke Claude.");
    return;
}

}

$pembuat ??= null; $olehAdmin ??= false; $status ??= BatchStatus::Menunggu; $dibuat ??= null;

DB::transaction(function () use ($brand, $NOMOR, $QTY, $umum, $daftar, $produk, $batchAda, $pembuat, $olehAdmin, $status, $dibuat) {
    $batch = $batchAda ?? Batch::create([
        'brand_id' => $brand->id,
        'nomor_batch' => $NOMOR,
        'tanggal_order' => '2026-12-17',
        'deadline' => '2027-12-17',
        'deadline_produksi' => '2027-01-17',
        'jenis_order' => 'full_order',
        'type_payment' => 'cash',
        'dp_nominal' => null,
        'status' => $status,
        'diajukan_oleh' => $pembuat?->id,
        'disetujui_oleh' => $olehAdmin ? $pembuat?->id : null,
        'tgl_approval' => $olehAdmin ? ($dibuat?->created_at ?? now()) : null,
    ]);

    foreach ($daftar as [$no, $sku, $spek]) {
        $p = $produk[$sku];
        $po = $batch->purchaseOrders()->create(array_merge($umum, $spek, [
            'product_id' => $p->id,
            'nomor_po' => 'PO.VJ.12.26.'.$no,
            'status_produksi' => 'antri',
            'tahap' => 'belanja_bahan',
            'tahap_updated_at' => now(),
        ]));
        $jenis = $p->category?->jenisProduksi()?->value ?? 'pendek';
        foreach ($QTY as $u => $q) {
            $po->sizeItems()->create(['ukuran' => $u, 'jenis' => $jenis, 'qty' => $q]);
        }
        echo "  + {$po->nomor_po}  {$p->nama_artikel}  ({$jenis})  ".array_sum($QTY)." pcs\n";
    }

    echo "\nSELESAI: {$NOMOR} ".($batchAda ? 'diisi ulang' : 'dibuat ulang')." (id {$batch->id}, status {$batch->status->value}, ".count($daftar).' PO, '.count($daftar) * array_sum($QTY)." pcs).\n";
});
