<?php

namespace App\Http\Controllers;

use App\Models\TechnicalUnitCash;
use Illuminate\Http\Request;
use Inertia\Inertia;

class TechnicalUnitCashController extends Controller
{
    /**
     * Tampilkan Halaman Utama Buku Kas Dan Unit Teknis
     */
    public function index()
    {
        $user = auth()->user();
        $canAccess = \App\Support\MobileAccess::can($user, 'technical_cash.view');

        if (!$canAccess) {
            return redirect()->route('dashboard')->with('error', 'Akses ditolak! Halaman Buku Kas Dan Unit Teknis khusus untuk Role Dan Unit Teknis.');
        }

        $cashes = TechnicalUnitCash::orderBy('date', 'asc')->orderBy('id', 'asc')->get()->map(function($cash) {
            $urls = \App\Support\CashReceipts::payload($cash, web: true);

            return [
                'id' => $cash->id,
                'date' => (string)($cash->getRawOriginal('date') ?? $cash->date),
                'description' => $cash->description,
                'debit' => (float)($cash->debit ?? 0),
                'credit' => (float)($cash->credit ?? 0),
                'balance' => (float)($cash->balance ?? 0),
                'receipt_path' => $rawPath,
                'receipt_urls' => $urls 
            ];
        });

        $totalSaldo = TechnicalUnitCash::latest('id')->first()?->balance ?? 0;

        return Inertia::render('TechnicalUnitCash/Index', [
            'cashes' => $cashes,
            'totalSaldo' => $totalSaldo
        ]);
    }

    /**
     * Tambah Transaksi Kas Dan Unit Teknis
     */
    public function store(Request $request)
    {
        $request->validate([
            'date' => 'required|date',
            'description' => 'required',
            'debit' => 'numeric|min:0',
            'credit' => 'numeric|min:0',
            'receipt_files.*' => 'nullable|file|mimes:jpeg,jpg,png,pdf|max:153600', 
        ]);

        $lastBalance = TechnicalUnitCash::latest('id')->first()?->balance ?? 0;
        $currentBalance = $lastBalance + ($request->debit ?? 0) - ($request->credit ?? 0);

        $storedPaths = [];
        if ($request->hasFile('receipt_files')) {
            foreach ($request->file('receipt_files') as $file) {
                $storedPaths[] = \App\Support\BerkasRahasia::simpan($file, 'receipts_technical_unit');
            }
        }

        $finalPathValue = count($storedPaths) > 0 ? json_encode($storedPaths) : null;
        $dateFormatted = is_string($request->date) ? substr($request->date, 0, 10) : $request->date;

        TechnicalUnitCash::create([
            'date' => $dateFormatted,
            'description' => $request->description,
            'debit' => $request->debit ?? 0,
            'credit' => $request->credit ?? 0,
            'balance' => $currentBalance,
            'receipt_path' => $finalPathValue 
        ]);

        return back()->with('success', 'Transaksi Kas Dan Unit Teknis berhasil dicatat.');
    }

    /**
     * Update Transaksi & Rekalkulasi Saldo Berkelanjutan
     */
    public function update(Request $request, $id)
    {
        $request->validate([
            'date' => 'required|date',
            'description' => 'required',
            'debit' => 'numeric|min:0',
            'credit' => 'numeric|min:0',
            'receipt_files.*' => 'nullable|file|mimes:jpeg,jpg,png,pdf|max:153600',
        ]);

        $cash = TechnicalUnitCash::findOrFail($id);
        $updateData = $request->only(['description', 'debit', 'credit']);
        $updateData['date'] = is_string($request->date) ? substr($request->date, 0, 10) : $request->date;

        if ($request->hasFile('receipt_files')) {
            \App\Support\CashReceipts::deleteAll($cash);

            $newPaths = [];
            foreach ($request->file('receipt_files') as $file) {
                $newPaths[] = \App\Support\BerkasRahasia::simpan($file, 'receipts_technical_unit');
            }
            $updateData['receipt_path'] = json_encode($newPaths);
        }

        $cash->update($updateData);

        // Rekalkulasi Seluruh Saldo Berjalan
        $this->recalculateBalances();

        return back()->with('success', 'Transaksi Kas Dan Unit Teknis berhasil diperbarui.');
    }

    /**
     * Hapus Transaksi & Rekalkulasi Saldo
     */
    public function destroy($id)
    {
        $cash = TechnicalUnitCash::findOrFail($id);

        \App\Support\CashReceipts::deleteAll($cash);

        $cash->delete();
        $this->recalculateBalances();

        return back()->with('success', 'Transaksi Kas Dan Unit Teknis berhasil dihapus.');
    }

    /**
     * Helper Rekalkulasi Saldo Kumulatif
     */
    private function recalculateBalances()
    {
        $all = TechnicalUnitCash::orderBy('date', 'asc')->orderBy('id', 'asc')->get();
        $runningBalance = 0;

        foreach ($all as $item) {
            $runningBalance += ($item->debit - $item->credit);
            $item->balance = $runningBalance;
            $item->save();
        }
    }

    /**
     * Toggle Hak Akses Modul Kas Teknis untuk User Spesifik (Admin Only)
     */
    public function toggleUserAccess(Request $request, $id)
    {
        if (auth()->user()->role !== 'admin') {
            return response()->json(['message' => 'Otoritas ditolak.'], 403);
        }

        $targetUser = \App\Models\User::findOrFail($id);
        $targetUser->can_access_technical_cash = !$targetUser->can_access_technical_cash;
        $targetUser->save();

        return back()->with('success', 'Status akses Buku Kas Dan Unit Teknis berhasil diperbarui.');
    }
}
