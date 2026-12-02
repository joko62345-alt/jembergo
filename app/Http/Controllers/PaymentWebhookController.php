<?php

namespace App\Http\Controllers;

use App\Models\Pembayaran;
use App\Models\Pemesanan;
use App\Models\PerubahanPemesanan;
use App\Services\BookingTicketService;
use App\Services\PaymentGateway\MidtransGateway;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PaymentWebhookController extends Controller
{
    /**
     * Memvalidasi notifikasi Midtrans lalu memperbarui pembayaran dan tiket.
     */
    public function handle(Request $request): JsonResponse
    {
        $data = $request->validate([
            'order_id' => ['required', 'string'],
            'status_code' => ['required', 'string'],
            'transaction_status' => ['required', 'string'],
            'transaction_id' => ['nullable', 'string'],
            'payment_type' => ['nullable', 'string'],
            'gross_amount' => ['required', 'numeric'],
            'signature_key' => ['required', 'string'],
        ]);

        // Pastikan callback asli, lalu cocokkan status/nominal langsung ke Midtrans.
        $expectedSignature = hash('sha512', $data['order_id'].$data['status_code'].$data['gross_amount'].config('services.midtrans.server_key'));
        if (! hash_equals($expectedSignature, $data['signature_key'])) {
            return response()->json(['message' => 'Invalid notification signature.'], 403);
        }

        try {
            $verified = app(MidtransGateway::class)->verify($data['order_id']);
        } catch (\Throwable $exception) {
            Log::error('Midtrans verification failed.', ['order_id' => $data['order_id'], 'error' => $exception->getMessage()]);

            return response()->json(['message' => 'Verification failed.'], 502);
        }

        $transactionStatus = strtolower((string) ($verified['transaction_status'] ?? $data['transaction_status']));
        $paymentType = strtolower((string) ($verified['payment_type'] ?? $data['payment_type'] ?? ''));
        $status = $this->mapStatus($transactionStatus, $verified['fraud_status'] ?? null);
        $transactionId = $verified['transaction_id'] ?? $data['transaction_id'] ?? null;
        $payment = Pembayaran::where('order_id', $data['order_id'])
            ->with(['pemesanan', 'perubahanPemesanan.pemesanan'])
            ->first();
        if (! $payment) {
            return response()->json(['message' => 'Order not found.'], 404);
        }
        $change = $payment->perubahanPemesanan;
        $booking = $change?->pemesanan ?? $payment->pemesanan;
        if (! $booking) {
            return response()->json(['message' => 'Order not found.'], 404);
        }

        $verifiedAmount = (float) ($verified['gross_amount'] ?? $data['gross_amount'] ?? 0);
        if (abs($verifiedAmount - (float) $payment->nominal) > 0.01) {
            return response()->json(['message' => 'Transaction amount mismatch.'], 422);
        }

        // Transaksi dan penguncian baris mencegah notifikasi berulang menerbitkan tiket dua kali.
        if ($change) {
            $processed = DB::transaction(function () use ($booking, $change, $payment, $status, $transactionStatus, $paymentType, $transactionId, $verified): bool {
                $lockedBooking = Pemesanan::query()->whereKey($booking->id_pemesanan)->lockForUpdate()->firstOrFail();
                $lockedPayment = Pembayaran::query()->whereKey($payment->id_pembayaran)->lockForUpdate()->firstOrFail();
                $lockedChange = PerubahanPemesanan::query()->whereKey($change->id_perubahan)->lockForUpdate()->firstOrFail();

                if ($lockedChange->status === 'PAID' || $lockedPayment->status_pembayaran === 'PAID') {
                    return false;
                }

                $lockedPayment->update([
                    'status_pembayaran' => $status,
                    'transaction_status' => $transactionStatus,
                    'payment_type' => $paymentType ?: $lockedPayment->payment_type,
                    'transaction_id' => $transactionId,
                    'gross_amount' => $verified['gross_amount'] ?? $lockedPayment->gross_amount,
                    'referensi_gateway' => $transactionId,
                    'paid_at' => $status === 'PAID' ? now() : null,
                    'waktu_pembayaran' => $status === 'PAID' ? now() : null,
                ]);
                $lockedChange->update(['status' => $status]);

                if ($status === 'PAID') {
                    app(BookingController::class)->applyChange(
                        $lockedBooking->fresh(['destinasi', 'detailPemesanan.jenisTiket']),
                        $lockedChange->fresh(),
                        ['status' => 'PAID', 'method' => 'QRIS', 'reference' => $transactionId],
                    );
                }

                return true;
            });

            return response()->json(['message' => $processed ? 'Notification processed.' : 'Already processed.']);
        }

        $processed = DB::transaction(function () use ($booking, $payment, $status, $transactionStatus, $paymentType, $transactionId, $verified): bool {
            $lockedBooking = Pemesanan::query()->whereKey($booking->id_pemesanan)->lockForUpdate()->firstOrFail();
            $lockedPayment = Pembayaran::query()->whereKey($payment->id_pembayaran)->lockForUpdate()->firstOrFail();

            if ($lockedBooking->status_pemesanan === 'CANCELLED' || $lockedPayment->status_pembayaran === 'CANCELLED' || $lockedPayment->status_pembayaran === 'PAID') {
                return false;
            }

            $lockedPayment->update([
                'status_pembayaran' => $status,
                'transaction_status' => $transactionStatus,
                'payment_type' => $paymentType ?: null,
                'transaction_id' => $transactionId,
                'gross_amount' => $verified['gross_amount'] ?? $payment->gross_amount,
                'referensi_gateway' => $transactionId,
                'paid_at' => $status === 'PAID' ? now() : null,
                'waktu_pembayaran' => $status === 'PAID' ? now() : null,
            ]);
            $lockedBooking->update(['status_pemesanan' => $status]);
            if ($status === 'PAID') {
                $freshBooking = $lockedBooking->fresh();
                if ($freshBooking->kanal_penjualan === 'LOKET') {
                    app(BookingTicketService::class)->issueForCounterSale($freshBooking);
                } else {
                    app(BookingTicketService::class)->issue($freshBooking);
                }
            }

            return true;
        });

        return response()->json(['message' => $processed ? 'Notification processed.' : 'Already processed.']);
    }

    private function mapStatus(string $transactionStatus, ?string $fraudStatus): string
    {
        return match ($transactionStatus) {
            'settlement' => 'PAID',
            'capture' => strtolower((string) $fraudStatus) === 'challenge' ? 'PENDING' : 'PAID',
            'expire' => 'EXPIRED',
            'cancel' => 'CANCELLED',
            'deny', 'failure' => 'FAILED',
            default => 'PENDING',
        };
    }
}
