<?php

namespace App\Http\Controllers;

use App\Models\AdminPariwisata;
use App\Models\Pemesanan;
use App\Models\Tiket;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\View\View;

class VerificationController extends Controller
{
    /**
     * Memeriksa kode booking/QR dan mengubah tiket valid menjadi USED.
     */
    public function index(): View
    {
        return view('admin.verification-page');
    }

    public function ticketScan(Request $request): View
    {
        return view('public.ticket-scan', ['scanData' => $this->ticketScanData($request)]);
    }

    public function ticketData(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->ticketScanData($request)]);
    }

    private function ticketScanData(Request $request): array
    {
        $data = $request->validate(['kode_qr' => ['required', 'string', 'max:740']]);
        $ticket = Tiket::query()
            ->with(['pemesanan.destinasi', 'pemesanan.pembayaran', 'pemesanan.detailPemesanan.jenisTiket'])
            ->where('kode_qr', $data['kode_qr'])
            ->firstOrFail();
        $booking = $ticket->pemesanan;
        $participants = $booking->kanal_penjualan === 'LOKET'
            ? $booking->detailPemesanan->map(fn ($detail): array => [
                'nama' => null,
                'jenis_tiket' => $detail->jenisTiket?->nama_jenis,
                'jumlah' => (int) $detail->jumlah,
            ])->values()
            : collect($booking->nama_anggota)
                ->prepend(['nama' => $booking->ketua_nama, 'id_jenis_tiket' => (int) $booking->jenis_tiket_ketua])
                ->values()
                ->map(function (array $participant) use ($booking): array {
                    $ticketTypeId = (int) ($participant['id_jenis_tiket'] ?? 0);

                    return [
                        'nama' => $participant['nama'],
                        'jenis_tiket' => $booking->detailPemesanan
                            ->firstWhere('id_jenis_tiket', $ticketTypeId)?->jenisTiket?->nama_jenis,
                        'jumlah' => 1,
                    ];
                });

        return [
            'kode_booking' => $booking->kode_booking,
            'destinasi' => $booking->destinasi?->nama_wisata,
            'tanggal_kunjungan' => $booking->tanggal_kunjungan?->toDateString(),
            'status_pembayaran' => $booking->pembayaran?->status_pembayaran,
            'total_harga' => (float) $booking->total_harga,
            'peserta' => $participants,
            'jumlah_peserta' => (int) $booking->detailPemesanan->sum('jumlah'),
            'status_tiket' => $ticket->status_tiket,
            'waktu_verifikasi' => $ticket->waktu_verifikasi?->toIso8601String(),
        ];
    }

    public function lookup(Request $request): View|RedirectResponse
    {
        $data = $request->validate(['kode_booking' => ['required', 'string', 'max:5000']]);
        $admin = AdminPariwisata::findOrFail(session('jg_user_id'));
        $rawInput = trim($data['kode_booking']);
        $scannedTicket = str_starts_with(strtoupper($rawInput), 'JGO-')
            ? null
            : Tiket::with('pemesanan')->where('kode_qr', $rawInput)->first();

        if ($scannedTicket) {
            $inputDetails = ['booking_code' => $scannedTicket->pemesanan->kode_booking, 'ticket_id' => null];
        } else {
            $inputDetails = $this->bookingDetailsFromInput($rawInput);
        }
        $bookingCode = $inputDetails['booking_code'];

        if (! $bookingCode) {
            return redirect()->route('admin.verification')->withInput()->with('verification_error', 'Kode booking atau QR grup tidak valid.');
        }

        $booking = Pemesanan::with(['customer', 'destinasi', 'pembayaran', 'tiket', 'detailPemesanan.jenisTiket'])
            ->where('kode_booking', $bookingCode)
            ->first();

        if (! $booking) {
            return redirect()->route('admin.verification')->withInput()->with('verification_error', 'Kode booking tidak ditemukan.');
        }

        if ((int) $booking->id_destinasi !== (int) $admin->id_destinasi) {
            return redirect()->route('admin.verification')->withInput()->with('verification_error', 'Kode booking bukan milik destinasi ini.');
        }

        $booking->expireTicketsIfPastVisitDate();
        $visitDate = $booking->tanggal_kunjungan
            ? Carbon::parse($booking->tanggal_kunjungan)->toDateString()
            : null;

        if ($visitDate === null) {
            return redirect()->route('admin.verification')->withInput()->with('verification_error', 'Tanggal kunjungan booking tidak tersedia.');
        }

        if ($visitDate !== null && $visitDate < today()->toDateString()) {
            return redirect()->route('admin.verification')->withInput()->with('verification_error', 'Tiket sudah kadaluarsa karena tanggal kunjungan telah lewat.');
        }

        if ($visitDate > today()->toDateString()) {
            return redirect()->route('admin.verification')->withInput()->with('verification_error', 'Tiket tidak dapat diverifikasi hari ini. Booking ini baru bisa diverifikasi pada tanggal '.Carbon::parse($visitDate)->format('d/m/Y').'.');
        }

        if ($visitDate === today()->toDateString()) {
            if ($booking->destinasi?->isClosedAt(now())) {
                return redirect()->route('admin.verification')->withInput()->with('verification_error', 'Tiket sudah kadaluarsa karena jam operasional destinasi telah berakhir.');
            }
        }

        if (! $booking->pembayaran || $booking->pembayaran->status_pembayaran !== 'PAID') {
            return redirect()->route('admin.verification')->withInput()->with('verification_error', 'Tiket belum dibayar.');
        }

        $ticket = $inputDetails['ticket_id']
            ? $booking->tiket->firstWhere('id_tiket', $inputDetails['ticket_id'])
            : $booking->tiket->firstWhere('status_tiket', 'ACTIVE');

        if (! $ticket) {
            return redirect()->route('admin.verification')->withInput()->with('verification_error', 'Kode tiket tidak sesuai dengan booking yang ditemukan.');
        }

        if ($ticket->status_tiket !== 'ACTIVE') {
            return redirect()->route('admin.verification')->withInput()->with('verification_error', 'Tiket tidak valid karena sudah digunakan atau telah dibatalkan.');
        }

        return view('admin.verification-page', [
            'booking' => $booking,
            'selectedTicketId' => $inputDetails['ticket_id'],
            'verificationSuccess' => 'Kode booking valid. Silakan verifikasi tiket.',
        ]);
    }

    private function bookingDetailsFromInput(string $input): array
    {
        $input = trim($input);

        if (str_starts_with(strtoupper($input), 'JGO-')) {
            return ['booking_code' => strtoupper($input), 'ticket_id' => null];
        }

        try {
            $payload = json_decode(Crypt::decryptString($input), true, 512, JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            return ['booking_code' => null, 'ticket_id' => null];
        }

        $bookingCode = $payload['booking_code'] ?? null;

        return [
            'booking_code' => is_string($bookingCode) && str_starts_with(strtoupper($bookingCode), 'JGO-') ? strtoupper($bookingCode) : null,
            'ticket_id' => null,
        ];
    }

    public function verify(Request $request): RedirectResponse
    {
        $data = $request->validate(['id_pemesanan' => ['required', 'integer'], 'id_tiket' => ['nullable', 'integer']]);
        $admin = AdminPariwisata::findOrFail(session('jg_user_id'));
        $booking = Pemesanan::with(['customer', 'destinasi', 'pembayaran', 'tiket'])
            ->where('id_pemesanan', $data['id_pemesanan'])
            ->where('id_destinasi', $admin->id_destinasi)
            ->firstOrFail();

        $booking->expireTicketsIfPastVisitDate();
        if (date('Y-m-d', strtotime((string) $booking->tanggal_kunjungan)) < today()->toDateString()) {
            return redirect()->route('admin.verification')->with('verification_error', 'Tiket sudah kadaluarsa karena tanggal kunjungan telah lewat.');
        }
        if (
            date('Y-m-d', strtotime((string) $booking->tanggal_kunjungan)) === today()->toDateString()
            && $booking->destinasi?->isClosedAt(now())
        ) {
            return redirect()->route('admin.verification')->with('verification_error', 'Tiket sudah kadaluarsa karena jam operasional destinasi telah berakhir.');
        }
        abort_if(! $booking->pembayaran || $booking->pembayaran->status_pembayaran !== 'PAID', 422, 'Tiket belum dibayar.');
        if (today()->lt($booking->tanggal_kunjungan)) {
            return redirect()->route('admin.verification')->with('verification_error', 'Tiket belum dapat diverifikasi. Jadwal kunjungan baru pada '.date('d/m/Y', strtotime((string) $booking->tanggal_kunjungan)).'.');
        }
        $ticketQuery = $booking->tiket()->where('status_tiket', 'ACTIVE');
        if (! empty($data['id_tiket'])) {
            $ticketQuery->where('id_tiket', $data['id_tiket']);
        }
        abort_if(! $ticketQuery->exists(), 422, 'Tiket sudah digunakan atau dibatalkan.');

        $ticketQuery->update(['status_tiket' => 'USED', 'waktu_verifikasi' => now('UTC')]);

        return redirect()->route('admin.verification')->with([
            'verification_success' => empty($data['id_tiket'])
                ? 'Booking valid. Semua tiket aktif telah berubah menjadi USED.'
                : 'Tiket valid. Status tiket telah berubah menjadi USED.',
            'receipt_booking_id' => $booking->id_pemesanan,
        ]);
    }

    public function receipt(int $id): View
    {
        $admin = AdminPariwisata::findOrFail(session('jg_user_id'));
        $booking = Pemesanan::with(['customer', 'destinasi', 'pembayaran', 'tiket', 'detailPemesanan.jenisTiket'])
            ->where('id_pemesanan', $id)
            ->where('id_destinasi', $admin->id_destinasi)
            ->whereHas('tiket', fn ($query) => $query->where('status_tiket', 'USED'))
            ->firstOrFail();

        return view('admin.verification-receipt', compact('booking'));
    }

    public function bookings(): View
    {
        $admin = AdminPariwisata::findOrFail(session('jg_user_id'));
        Pemesanan::expirePendingPayments($admin->id_destinasi);
        Pemesanan::expireTicketsPastVisitDate($admin->id_destinasi);
        $destinationBooking = fn ($query) => $query->where('id_destinasi', $admin->id_destinasi);
        $verifiedBookingIds = Tiket::where('status_tiket', 'USED')
            ->whereHas('pemesanan', $destinationBooking)
            ->distinct()
            ->pluck('id_pemesanan');
        $report = [
            'tickets' => Tiket::where('status_tiket', 'USED')->whereHas('pemesanan', $destinationBooking)->count(),
            'bookings' => $verifiedBookingIds->count(),
            'revenue' => Pemesanan::whereIn('id_pemesanan', $verifiedBookingIds)->sum('total_harga'),
        ];
        $bookings = Pemesanan::with([
            'customer',
            'pembayaran',
            'tiket' => fn ($query) => $query->orderBy('id_tiket'),
        ])
            ->where('id_destinasi', $admin->id_destinasi)
            ->where('status_pemesanan', 'PAID')
            ->latest('tanggal_pemesanan')
            ->paginate(20);

        return view('admin.bookings', compact('bookings', 'report'));
    }
}
