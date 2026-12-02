<?php

namespace App\Http\Controllers;

use App\Http\Resources\Api\V1\BookingResource;
use App\Models\Customer;
use App\Models\DestinasiWisata;
use App\Models\Pembayaran;
use App\Models\Pemesanan;
use App\Models\PerubahanPemesanan;
use App\Services\BookingTicketService;
use App\Services\PaymentGateway\MidtransGateway;
use App\Services\PaymentGateway\PaymentGateway;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class BookingController extends Controller
{
    /**
     * Mengelola alur pemesanan customer web dan aplikasi mobile.
     */
    public function create(Request $request, int $id): View
    {
        $customer = Customer::findOrFail(auth('sanctum')->id() ?? session('jg_user_id'));
        $destination = DestinasiWisata::with('jenisTiket')->findOrFail($id);
        $existingBooking = $request->filled('booking_id')
            ? $this->resumableBooking((int) $request->input('booking_id'), $id)
            : null;
        $quota = $destination->kuota_harian_aktif === 'aktif' ? $destination->kuota_harian : null;
        $ticketOptions = $destination->jenisTiket->map(function ($ticket): array {
            return [
                'id' => $ticket->id_jenis_tiket,
                'label' => $ticket->nama_jenis.' - Rp '.number_format($ticket->harga, 0, ',', '.'),
            ];
        })->values()->all();

        return view('customer.booking-create', compact('customer', 'destination', 'ticketOptions', 'quota', 'existingBooking'));
    }

    public function quotaAvailability(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['date' => ['required', 'date', 'after_or_equal:today']]);
        $destination = DestinasiWisata::findOrFail($id);

        return response()->json([
            'enabled' => $destination->kuota_harian_aktif === 'aktif',
            'remaining' => $destination->kuota_harian_aktif === 'aktif'
                ? max(0, $destination->kuota_harian - $destination->bookedTicketsForDate($data['date']))
                : null,
        ]);
    }

    public function store(Request $request, int $id): JsonResponse|RedirectResponse
    {
        if (! Schema::hasTable('pemesanan') || ! Schema::hasColumn('pemesanan', 'ketua_nama') || ! Schema::hasColumn('pemesanan', 'nama_anggota') || ! Schema::hasColumn('pemesanan', 'jenis_tiket_ketua')) {
            if ($this->isApiRequest($request)) {
                abort(503, 'Struktur database pemesanan belum diperbarui. Jalankan php artisan migrate terlebih dahulu.');
            }

            return back()->withInput()->withErrors(['booking' => 'Struktur database tiket kelompok belum diperbarui. Jalankan php artisan migrate terlebih dahulu.']);
        }

        $destination = DestinasiWisata::with('jenisTiket')->findOrFail($id);
        abort_if($destination->status_aktif !== 'aktif', 422, 'Destinasi wisata ini sudah tidak aktif untuk pemesanan baru.');

        $request->merge([
            'tanggal_kunjungan' => trim((string) $request->input('tanggal_kunjungan')),
        ]);

        $maxVisitDate = now()->addMonths(2)->endOfDay();
        $data = $request->validate([
            'tanggal_kunjungan' => [
                'required',
                'date',
                'after_or_equal:today',
                'before_or_equal:'.$maxVisitDate->format('Y-m-d'),
            ],
            'ketua_nama' => ['required', 'string', 'max:150', 'regex:/^[\p{L}\s]+$/u'],
            'ketua_email' => ['required', 'email', 'max:150', 'regex:/@gmail\.com$/i'],
            'ketua_no_hp' => ['required', 'regex:/^(?:[0-9]{10,12}|\+[0-9]{10,15})$/'],
            'booking_id' => ['nullable', 'integer'],
            'peserta' => ['required', 'array', 'min:1', 'max:10'],
            'peserta.*.nama' => ['required', 'string', 'max:150', 'regex:/^[\p{L}\s]+$/u'],
            'peserta.*.id_jenis_tiket' => ['required', 'integer', 'exists:jenis_tiket,id_jenis_tiket'],
        ], [
            'tanggal_kunjungan.before_or_equal' => 'Tanggal kunjungan maksimal 2 bulan dari hari ini.',
            'ketua_nama.regex' => 'Nama lengkap hanya boleh berisi huruf dan spasi.',
            'ketua_email.regex' => 'Email harus menggunakan alamat @gmail.com.',
            'ketua_no_hp.regex' => 'Gunakan 10-12 digit lokal atau awali + untuk nomor internasional (maksimal 15 digit).',
            'peserta.*.nama.regex' => 'Nama peserta hanya boleh berisi huruf dan spasi.',
        ]);
        if ($data['tanggal_kunjungan'] === today()->toDateString() && $destination->isClosedAt(now())) {
            throw ValidationException::withMessages([
                'tanggal_kunjungan' => 'Pemesanan untuk hari ini sudah ditutup. Silakan pilih tanggal berikutnya.',
            ]);
        }

        $participants = collect($data['peserta']);
        $availableTypes = $destination->jenisTiket->keyBy('id_jenis_tiket');
        abort_if($participants->contains(fn (array $participant) => ! $availableTypes->has((int) $participant['id_jenis_tiket'])), 422, 'Jenis tiket tidak tersedia untuk destinasi ini.');
        $members = $participants->skip(1)->map(fn (array $participant) => ['nama' => trim((string) $participant['nama']), 'id_jenis_tiket' => (int) $participant['id_jenis_tiket']])->filter(fn (array $participant) => filled($participant['nama']))->values()->all();
        $total = $participants->sum(fn (array $participant) => $availableTypes[(int) $participant['id_jenis_tiket']]->harga);

        $existingBooking = filled($data['booking_id'] ?? null)
            ? $this->resumableBooking((int) $data['booking_id'], $destination->id_destinasi)
            : null;

        if ($this->hasDuplicateBookingIdentity($data, $existingBooking?->id_pemesanan)) {
            if ($this->isApiRequest($request)) {
                throw ValidationException::withMessages([
                    'booking' => 'Nomor telepon tersebut sudah digunakan untuk pemesanan pada destinasi dan tanggal yang sama.',
                ]);
            }

            return back()->withInput()->withErrors([
                'booking' => 'Nomor telepon tersebut sudah digunakan untuk pemesanan pada destinasi dan tanggal yang sama.',
            ]);
        }

        if ($destination->kuota_harian_aktif === 'aktif') {
            $booked = $destination->bookedTicketsForDate($data['tanggal_kunjungan']);
            if ($booked + $participants->count() > (int) $destination->kuota_harian) {
                $message = 'Kuota pada tanggal tersebut tersisa '.max(0, (int) $destination->kuota_harian - $booked).' peserta.';
                if ($this->isApiRequest($request)) {
                    throw ValidationException::withMessages(['tanggal_kunjungan' => $message]);
                }

                return back()->withInput()->withErrors(['tanggal_kunjungan' => $message]);
            }
        }

        // Pesanan, rincian tiket per jenis, dan tagihan awal harus tersimpan bersama.
        $booking = app(DatabaseManager::class)->transaction(function () use ($data, $destination, $participants, $members, $total, $availableTypes, $existingBooking): Pemesanan {
            $bookingDetails = [
                'id_customer' => auth('sanctum')->id() ?? session('jg_user_id'),
                'ketua_nama' => $data['ketua_nama'],
                'ketua_email' => $data['ketua_email'],
                'ketua_no_hp' => $data['ketua_no_hp'],
                'jenis_tiket_ketua' => (int) $participants->first()['id_jenis_tiket'],
                'nama_anggota' => $members,
                'id_destinasi' => $destination->id_destinasi,
                'tanggal_kunjungan' => $data['tanggal_kunjungan'],
                'total_harga' => $total,
                'status_pemesanan' => 'PENDING',
            ];

            if ($existingBooking) {
                $booking = $existingBooking;
                $booking->update($bookingDetails);
                $booking->detailPemesanan()->delete();
            } else {
                $booking = Pemesanan::create([
                    ...$bookingDetails,
                    'kode_booking' => 'JGO-'.now()->format('Ymd').'-'.strtoupper(Str::random(5)),
                    'tanggal_pemesanan' => now(),
                    'batas_waktu_pembayaran' => now()->addHours(2),
                ]);
            }

            foreach ($participants->groupBy('id_jenis_tiket') as $typeId => $group) {
                $price = $availableTypes[(int) $typeId]->harga;
                $booking->detailPemesanan()->create([
                    'id_jenis_tiket' => $typeId,
                    'jumlah' => $group->count(),
                    'subtotal' => $price * $group->count(),
                ]);
            }

            $booking->pembayaran()->updateOrCreate([], [
                'nominal' => $booking->total_harga,
                'status_pembayaran' => 'PENDING',
            ]);

            return $booking;
        });

        if ($this->isApiRequest($request)) {
            $booking->load(['destinasi', 'detailPemesanan.jenisTiket', 'pembayaran', 'tiket']);

            return response()->json(['data' => (new BookingResource($booking))->resolve()], 201);
        }

        return redirect()->route('customer.checkout', $booking->id_pemesanan)->with('open_snap', true);
    }

    private function hasDuplicateBookingIdentity(array $data, ?int $ignoredBookingId = null): bool
    {
        $candidatePhone = $this->normalizePhoneNumber((string) $data['ketua_no_hp']);
        $candidateVisitDate = $data['tanggal_kunjungan'] ?? null;
        $candidateDestinationId = request()->route('id') ?? null;

        if ($candidatePhone === '' || ! $candidateVisitDate || ! $candidateDestinationId) {
            return false;
        }

        return Pemesanan::query()
            ->when($ignoredBookingId !== null, fn ($query) => $query->where('id_pemesanan', '!=', $ignoredBookingId))
            ->whereNotNull('ketua_nama')
            ->whereNotNull('ketua_email')
            ->whereNotNull('ketua_no_hp')
            ->whereDate('tanggal_kunjungan', $candidateVisitDate)
            ->where('id_destinasi', (int) $candidateDestinationId)
            ->where('status_pemesanan', '!=', 'CANCELLED')
            ->get()
            ->contains(function (Pemesanan $booking) use ($candidatePhone): bool {
                $currentName = strtolower(trim((string) $booking->ketua_nama));
                $currentEmail = strtolower(trim((string) $booking->ketua_email));
                $currentPhone = $this->normalizePhoneNumber((string) $booking->ketua_no_hp);

                return $currentPhone !== ''
                    && $currentPhone === $candidatePhone;
            });
    }

    private function resumableBooking(int $bookingId, int $destinationId): Pemesanan
    {
        return Pemesanan::query()
            ->whereKey($bookingId)
            ->where('id_customer', auth('sanctum')->id() ?? session('jg_user_id'))
            ->where('id_destinasi', $destinationId)
            ->where('status_pemesanan', 'PENDING')
            ->where('batas_waktu_pembayaran', '>', now())
            ->whereDoesntHave('tiket')
            ->whereHas('pembayaran', function ($query): void {
                $query->where('status_pembayaran', 'PENDING')
                    ->whereNull('order_id')
                    ->whereNull('snap_token')
                    ->whereNull('transaction_id')
                    ->whereNull('qris_url');
            })
            ->with('detailPemesanan')
            ->firstOrFail();
    }

    private function normalizePhoneNumber(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', trim($phone));

        if ($digits === '') {
            return '';
        }

        if (str_starts_with($digits, '62')) {
            return '0'.substr($digits, 2);
        }

        return str_starts_with($digits, '0') ? $digits : $digits;
    }

    public function checkout(int $id): View|JsonResponse
    {
        $booking = $this->ownedBooking($id);
        abort_if($booking->status_pemesanan === 'CANCELLED', 410, 'Pesanan ini sudah dibatalkan.');
        $booking->expireTicketsIfPastVisitDate();
        if ($this->isApiRequest(request())) {
            if (! $this->syncPaymentStatus($booking)) {
                return response()->json([
                    'message' => 'Status pembayaran belum dapat diverifikasi oleh Midtrans. Coba periksa koneksi server dan credential Midtrans.',
                ], 502);
            }
            $payment = $booking->pembayaran?->fresh();

            return response()->json(['data' => [
                ...$this->paymentData($payment),
            ]]);
        }
        if (request()->expectsJson()) {
            if (! $this->syncPaymentStatus($booking)) {
                return response()->json([
                    'message' => 'Status pembayaran belum dapat diverifikasi oleh Midtrans. Coba periksa koneksi server dan credential Midtrans.',
                ], 502);
            }

            return response()->json(['status' => $booking->pembayaran?->fresh()->status_pembayaran ?? 'PENDING']);
        }

        return view('customer.checkout', compact('booking'));
    }

    public function pay(Request $request, int $id): JsonResponse|RedirectResponse
    {
        return app(DatabaseManager::class)->transaction(function () use ($request, $id): JsonResponse|RedirectResponse {
            $booking = Pemesanan::query()
                ->whereKey($id)
                ->where('id_customer', auth('sanctum')->id() ?? session('jg_user_id'))
                ->with(['destinasi', 'detailPemesanan.jenisTiket', 'pembayaran', 'tiket'])
                ->lockForUpdate()
                ->firstOrFail();
            abort_if($booking->status_pemesanan === 'CANCELLED', 410, 'Pesanan ini sudah dibatalkan.');
            abort_if($booking->status_pemesanan === 'PAID' || $booking->tiket()->exists(), 422, 'Pesanan ini sudah dibayar dan e-ticket sudah dibuat.');
            abort_if(
                $booking->status_pemesanan === 'EXPIRED'
                    || ($booking->batas_waktu_pembayaran !== null && $booking->batas_waktu_pembayaran->isPast()),
                422,
                'Batas waktu pembayaran telah berakhir. Buat pemesanan baru untuk melanjutkan.',
            );
            $existingPayment = $booking->pembayaran;
            if ($existingPayment?->status_pembayaran === 'PENDING' && ($existingPayment->qris_url || $existingPayment->snap_token)) {
                if ($this->isApiRequest($request)) {
                    return response()->json(['data' => [
                        ...$this->paymentData($existingPayment),
                    ]]);
                }

                return $existingPayment->qris_url
                    ? redirect()->route('customer.qris', $id)
                    : redirect()->route('customer.checkout', $id);
            }
            // Gunakan gateway yang dikonfigurasi; pembayaran yang sudah dibuat dipakai ulang.
            try {
                $payment = app(PaymentGateway::class)->createPayment($booking, 'QRIS');
            } catch (\Throwable $exception) {
                report($exception);
                if ($this->isApiRequest($request)) {
                    return response()->json(['message' => 'Pembayaran belum dapat dibuat. Silakan coba kembali.'], 502);
                }

                return redirect()->route('customer.checkout', $id)->withErrors([
                    'payment' => 'Pembayaran Midtrans belum dapat dibuat: '.$exception->getMessage(),
                ]);
            }
            if ($this->isApiRequest($request) && empty($payment['qris_url']) && empty($payment['snap_token'])) {
                return response()->json([
                    'message' => 'Pembayaran Midtrans belum siap. Pastikan gateway Midtrans telah dikonfigurasi.',
                ], 503);
            }
            if (empty($payment['qris_url']) && empty($payment['snap_token'])) {
                return redirect()->route('customer.checkout', $id)->withErrors([
                    'payment' => 'Pembayaran belum siap. Silakan coba kembali.',
                ]);
            }
            $booking->pembayaran()->update([
                'order_id' => $payment['order_id'],
                'snap_token' => $payment['snap_token'] ?? null,
                'transaction_id' => $payment['transaction_id'],
                'metode_pembayaran' => 'QRIS', 'status_pembayaran' => 'PENDING',
                'transaction_status' => $payment['transaction_status'], 'payment_type' => $payment['payment_type'],
                'gross_amount' => $payment['gross_amount'], 'referensi_gateway' => $payment['reference'],
                'qris_url' => $payment['qris_url'] ?? null, 'qris_expires_at' => $payment['qris_expires_at'] ?? null,
            ]);

            if ($this->isApiRequest($request)) {
                $payment = $booking->pembayaran()->firstOrFail();

                return response()->json(['data' => $this->paymentData($payment)], 201);
            }

            return ! empty($payment['qris_url'])
                ? redirect()->route('customer.qris', $booking->id_pemesanan)
                : redirect()->route('customer.checkout', $booking->id_pemesanan);
        });
    }

    public function cancel(Request $request, int $id): JsonResponse|RedirectResponse
    {
        app(DatabaseManager::class)->transaction(function () use ($id): void {
            $booking = Pemesanan::query()
                ->whereKey($id)
                ->where('id_customer', auth('sanctum')->id() ?? session('jg_user_id'))
                ->lockForUpdate()
                ->firstOrFail();
            $payment = Pembayaran::query()
                ->where('id_pemesanan', $booking->id_pemesanan)
                ->whereNull('id_perubahan')
                ->lockForUpdate()
                ->firstOrFail();

            abort_if(
                $booking->status_pemesanan !== 'PENDING'
                    || $payment->status_pembayaran !== 'PENDING'
                    || filled($payment->order_id)
                    || filled($payment->snap_token)
                    || filled($payment->qris_url)
                    || filled($payment->transaction_id)
                    || filled($payment->referensi_gateway)
                    || $booking->tiket()->exists(),
                422,
                'Pesanan hanya dapat dibatalkan sebelum pembayaran dimulai.',
            );

            $booking->update(['status_pemesanan' => 'CANCELLED']);
            $payment->update([
                'status_pembayaran' => 'CANCELLED',
                'transaction_status' => 'cancel',
            ]);
        });

        if ($this->isApiRequest($request)) {
            return response()->json([
                'message' => 'Pesanan berhasil dibatalkan.',
                'data' => ['id' => $id, 'status' => 'CANCELLED'],
            ]);
        }

        return redirect()->route('home')->with('success', 'Pesanan berhasil dibatalkan.');
    }

    public function reschedule(Request $request, int $id): RedirectResponse
    {
        return redirect()->route('customer.manage', $id)->withInput($request->only('tanggal_kunjungan'));
    }

    public function addMembers(Request $request, int $id): RedirectResponse
    {
        return redirect()->route('customer.manage', $id)->withInput($request->all());
    }

    public function apiManage(Request $request, int $id): JsonResponse
    {
        $booking = $this->ownedBooking($id);
        $this->ensureActivePaidBooking($booking);
        $destination = $booking->destinasi;
        $ticketTypes = $destination->jenisTiket->map(fn ($ticketType): array => [
            'id' => $ticketType->id_jenis_tiket,
            'name' => $ticketType->nama_jenis,
            'price' => (float) $ticketType->harga,
        ])->values();
        $ticketTypeById = $ticketTypes->keyBy('id');
        $participants = collect([[
            'nama' => $booking->ketua_nama,
            'id_jenis_tiket' => $booking->jenis_tiket_ketua,
        ]])->concat($booking->nama_anggota ?? [])->map(function (array $participant) use ($ticketTypeById): array {
            $ticketType = $ticketTypeById->get((int) ($participant['id_jenis_tiket'] ?? 0));

            return [
                'name' => (string) ($participant['nama'] ?? ''),
                'ticket_type_id' => $ticketType['id'] ?? null,
                'ticket_type_name' => $ticketType['name'] ?? 'Tiket',
                'ticket_price' => $ticketType['price'] ?? 0,
            ];
        })->values();
        $pendingChange = $booking->perubahan()
            ->where('status', 'PENDING')
            ->latest('id_perubahan')
            ->first();

        return response()->json(['data' => [
            'booking' => [
                'id' => $booking->id_pemesanan,
                'code' => $booking->kode_booking,
                'visit_date' => $booking->tanggal_kunjungan->toDateString(),
                'total_amount' => (float) $booking->total_harga,
                'status' => $booking->status_pemesanan,
                'leader' => [
                    'name' => $booking->ketua_nama,
                    'email' => $booking->ketua_email,
                    'phone' => $booking->ketua_no_hp,
                ],
                'participants' => $participants,
                'destination' => [
                    'id' => $destination->id_destinasi,
                    'name' => $destination->nama_wisata,
                    'location' => $destination->alamat,
                    'latitude' => $destination->latitude,
                    'longitude' => $destination->longitude,
                ],
            ],
            'ticket_types' => $ticketTypes,
            'remaining_slots' => max(0, 10 - $participants->count()),
            'pending_change' => $pendingChange === null ? null : [
                'id' => $pendingChange->id_perubahan,
                'amount' => (float) $pendingChange->nominal,
                'status' => $pendingChange->status,
            ],
        ]]);
    }

    public function manage(int $id): View
    {
        $booking = $this->ownedBooking($id);
        $this->ensureActivePaidBooking($booking);
        $pending = $booking->perubahan()->where('status', 'PENDING')->latest('id_perubahan')->first();
        $pendingData = $pending?->anggota_baru ?? [];
        $pendingPaymentStarted = $pending !== null && $this->changePaymentStarted($pending);

        return view('customer.manage-trip', compact('booking', 'pending', 'pendingData', 'pendingPaymentStarted'));
    }

    public function reviewChanges(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $booking = $this->ownedBooking($id);
        $this->ensureActivePaidBooking($booking);
        $pendingChange = $booking->perubahan()
            ->where('status', 'PENDING')
            ->latest('id_perubahan')
            ->first();
        if ($pendingChange !== null && $this->changePaymentStarted($pendingChange)) {
            if ($this->isApiRequest($request)) {
                return response()->json(['data' => [
                    'id' => $pendingChange->id_perubahan,
                    'status' => $pendingChange->status,
                    'amount' => (float) $pendingChange->nominal,
                ]]);
            }

            return redirect()->route('customer.change.checkout', [$id, $pendingChange->id_perubahan]);
        }

        $maxVisitDate = now()->addMonths(2)->endOfDay();
        $data = $request->validate([
            'tanggal_kunjungan' => [
                'required',
                'date',
                'after_or_equal:today',
                'before_or_equal:'.$maxVisitDate->format('Y-m-d'),
            ],
            'anggota' => ['nullable', 'array', 'max:'.max(0, 10 - (1 + count($booking->nama_anggota ?? [])))],
            'anggota.*.nama' => ['nullable', 'string', 'max:150'],
            'anggota.*.id_jenis_tiket' => ['nullable', 'integer', 'exists:jenis_tiket,id_jenis_tiket'],
        ], [
            'tanggal_kunjungan.before_or_equal' => 'Tanggal kunjungan maksimal 2 bulan dari hari ini.',
        ]);

        $destination = $booking->destinasi()->with('jenisTiket')->firstOrFail();
        $availableTypes = $destination->jenisTiket->keyBy('id_jenis_tiket');
        $rawMembers = collect($data['anggota'] ?? []);
        abort_if($rawMembers->contains(fn (array $member): bool => (bool) ($member['nama'] ?? '') !== (bool) ($member['id_jenis_tiket'] ?? '')), 422, 'Nama dan jenis tiket anggota harus diisi lengkap.');
        $members = $rawMembers->filter(fn (array $member): bool => filled($member['nama'] ?? null) && filled($member['id_jenis_tiket'] ?? null))->map(fn (array $member): array => [
            'nama' => trim((string) $member['nama']),
            'id_jenis_tiket' => (int) $member['id_jenis_tiket'],
            'harga' => (float) $availableTypes[(int) $member['id_jenis_tiket']]->harga,
        ])->filter(fn (array $member): bool => filled($member['nama']))->values();
        abort_if($members->contains(fn (array $member): bool => ! $availableTypes->has($member['id_jenis_tiket'])), 422, 'Jenis tiket tidak tersedia untuk destinasi ini.');
        if ($data['tanggal_kunjungan'] === date('Y-m-d', strtotime((string) $booking->tanggal_kunjungan)) && $members->isEmpty()) {
            return redirect()->route('customer.manage', $id)->withInput()->with('change_error', 'Pilih tanggal baru atau tambahkan minimal satu tiket terlebih dahulu.');
        }

        // Perubahan tanggal/anggota disimpan sebagai permintaan terpisah sampai tagihan lunas.
        $changeData = [
            'anggota_baru' => ['tanggal_kunjungan' => $data['tanggal_kunjungan'], 'anggota' => $members->all()],
            'nominal' => $members->sum('harga'),
        ];
        [$change, $created] = app(DatabaseManager::class)->transaction(function () use ($booking, $changeData): array {
            $lockedBooking = Pemesanan::query()->whereKey($booking->getKey())->lockForUpdate()->firstOrFail();
            $pendingChange = $lockedBooking->perubahan()
                ->where('status', 'PENDING')
                ->latest('id_perubahan')
                ->lockForUpdate()
                ->first();

            if ($pendingChange !== null) {
                if (! $this->changePaymentStarted($pendingChange)) {
                    $pendingChange->update($changeData);
                }

                return [$pendingChange, false];
            }

            return [PerubahanPemesanan::create([
                'id_pemesanan' => $lockedBooking->id_pemesanan,
                ...$changeData,
                'status' => 'PENDING',
            ]), true];
        });

        if ($this->isApiRequest($request)) {
            return response()->json(['data' => [
                'id' => $change->id_perubahan,
                'status' => $change->status,
                'amount' => (float) $change->nominal,
            ]], $created ? 201 : 200);
        }

        return redirect()->route('customer.change.checkout', [$id, $change->id_perubahan]);
    }

    public function additionalCheckout(int $id, int $change): View|JsonResponse|RedirectResponse
    {
        $booking = $this->ownedBooking($id);
        $this->ensureActivePaidBooking($booking);
        $change = $this->ownedChange($booking, $change)->load('pembayaran');
        abort_if(! in_array($change->status, ['PENDING', 'FAILED', 'EXPIRED'], true), 422, 'Tagihan tambahan ini sudah diproses.');
        if (request()->expectsJson()) {
            if (! $this->syncChangePaymentStatus($booking, $change)) {
                return response()->json([
                    'message' => 'Status pembayaran belum dapat diverifikasi oleh Midtrans. Coba periksa koneksi server dan credential Midtrans.',
                ], 502);
            }

            return response()->json(['status' => $change->fresh()->status]);
        }
        if ($change->status === 'PENDING' && $change->pembayaran?->qris_url) {
            return redirect()->route('customer.change.qris', [$id, $change->id_perubahan]);
        }
        $changeData = $this->changeData($change);

        return view('customer.change-checkout', compact('booking', 'change', 'changeData'));
    }

    public function payAdditional(Request $request, int $id, int $change): RedirectResponse|JsonResponse
    {
        $booking = $this->ownedBooking($id);
        $this->ensureActivePaidBooking($booking);
        $change = $this->ownedChange($booking, $change)->load('pembayaran');
        abort_if(! in_array($change->status, ['PENDING', 'FAILED', 'EXPIRED'], true), 422, 'Tagihan tambahan ini sudah diproses.');
        if ($change->status === 'PENDING' && $change->pembayaran?->qris_url) {
            if ($this->isApiRequest($request)) {
                return response()->json(['data' => $this->changePaymentData($booking, $change)]);
            }

            return $change->pembayaran->qris_url
                ? redirect()->route('customer.change.qris', [$id, $change->id_perubahan])
                : redirect()->route('customer.change.checkout', [$id, $change->id_perubahan]);
        }
        if ((float) $change->nominal <= 0) {
            $this->applyChange($booking, $change, ['status' => 'CONFIRMED', 'method' => null, 'reference' => null]);

            if ($this->isApiRequest($request)) {
                return response()->json(['data' => [
                    'id' => $change->id_perubahan,
                    'status' => 'CONFIRMED',
                    'amount' => 0,
                ]]);
            }

            return redirect()->route('customer.ticket', $id)->with('success', 'Perubahan perjalanan berhasil dikonfirmasi.');
        }

        try {
            $gateway = app(PaymentGateway::class);
            $payment = call_user_func([$gateway, 'createPaymentForAmount'], $booking, 'QRIS', (float) $change->nominal);
        } catch (\Throwable $exception) {
            report($exception);

            if ($this->isApiRequest($request)) {
                return response()->json(['message' => 'Pembayaran tambahan belum dapat dibuat. Silakan coba kembali.'], 502);
            }

            return redirect()->route('customer.change.checkout', [$id, $change->id_perubahan])->withErrors([
                'payment' => 'Pembayaran tambahan Midtrans gagal dibuat: '.$exception->getMessage(),
            ]);
        }
        if (empty($payment['qris_url']) && empty($payment['snap_token'])) {
            if ($this->isApiRequest($request)) {
                return response()->json(['message' => 'Pembayaran tambahan belum siap. Silakan coba kembali.'], 503);
            }

            return redirect()->route('customer.change.checkout', [$id, $change->id_perubahan])->withErrors([
                'payment' => 'Pembayaran tambahan belum siap. Silakan coba kembali.',
            ]);
        }

        $change->pembayaran()->updateOrCreate([], [
            'id_pemesanan' => $booking->id_pemesanan,
            'order_id' => $payment['order_id'],
            'snap_token' => $payment['snap_token'] ?? null,
            'transaction_id' => $payment['transaction_id'],
            'metode_pembayaran' => 'QRIS',
            'nominal' => $change->nominal,
            'status_pembayaran' => 'PENDING',
            'transaction_status' => $payment['transaction_status'], 'payment_type' => 'qris',
            'gross_amount' => $payment['gross_amount'], 'referensi_gateway' => $payment['reference'],
            'qris_url' => $payment['qris_url'] ?? null, 'qris_expires_at' => $payment['qris_expires_at'] ?? null,
        ]);
        $change->update(['status' => 'PENDING']);

        if ($this->isApiRequest($request)) {
            return response()->json(['data' => $this->changePaymentData($booking, $change->fresh('pembayaran'))], 201);
        }

        return ! empty($payment['qris_url'])
            ? redirect()->route('customer.change.qris', [$id, $change->id_perubahan])
            : redirect()->route('customer.change.checkout', [$id, $change->id_perubahan]);
    }

    public function qrisPayment(int $id): View|JsonResponse
    {
        $booking = $this->ownedBooking($id);
        abort_if($booking->status_pemesanan === 'CANCELLED', 410, 'Pesanan ini sudah dibatalkan.');
        $payment = $booking->pembayaran;
        if (request()->expectsJson()) {
            if (! $this->syncPaymentStatus($booking)) {
                return response()->json([
                    'message' => 'Status pembayaran belum dapat diverifikasi oleh Midtrans. Coba periksa koneksi server dan credential Midtrans.',
                ], 502);
            }

            return response()->json(['status' => $payment?->fresh()->status_pembayaran ?? 'PENDING']);
        }
        abort_if(! $payment || $payment->status_pembayaran === 'PAID', 422, 'Transaksi QRIS ini sudah selesai.');

        return view('customer.qris-payment', ['booking' => $booking, 'payment' => $payment, 'change' => null]);
    }

    public function qrisImage(int $id): Response
    {
        $booking = $this->ownedBooking($id);
        abort_if($booking->status_pemesanan === 'CANCELLED', 410, 'Pesanan ini sudah dibatalkan.');
        abort_if(! $booking->pembayaran?->qris_url, 404, 'Gambar kode pembayaran tidak ditemukan.');

        return $this->paymentQrImage($booking->pembayaran->qris_url);
    }

    public function additionalQrisImage(int $id, int $change): Response
    {
        $booking = $this->ownedBooking($id);
        $payment = $this->ownedChange($booking, $change)->pembayaran;
        abort_if(! $payment?->qris_url, 404, 'Gambar kode pembayaran tidak ditemukan.');

        return $this->paymentQrImage($payment->qris_url);
    }

    public function apiAdditionalQrisImage(int $id, int $change): Response
    {
        $booking = $this->ownedBooking($id);
        $payment = $this->ownedChange($booking, $change)->pembayaran;
        abort_if(! $payment?->qris_url, 404, 'Gambar kode pembayaran tidak ditemukan.');

        return $this->paymentQrImage($payment->qris_url);
    }

    public function apiQrisImage(int $id): Response
    {
        $booking = $this->ownedBooking($id);
        abort_if(! $booking->pembayaran?->qris_url, 404, 'Gambar kode pembayaran tidak ditemukan.');

        return $this->paymentQrImage($booking->pembayaran->qris_url);
    }

    private function paymentQrImage(string $url): Response
    {
        $image = app(MidtransGateway::class)->fetchQrCodeImage($url);

        return response($image->body(), 200, [
            'Content-Type' => $image->header('Content-Type'),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function syncPaymentStatus(Pemesanan $booking): bool
    {
        $payment = $booking->pembayaran;
        if (! $payment || ! $payment->order_id || in_array($booking->status_pemesanan, ['PAID', 'CANCELLED'], true)) {
            return true;
        }

        try {
            $verified = app(MidtransGateway::class)->verify($payment->order_id);
        } catch (\Throwable $exception) {
            Log::warning('Midtrans status check failed.', ['order_id' => $payment->order_id, 'error' => $exception->getMessage()]);

            return false;
        }
        $transactionStatus = strtolower((string) ($verified['transaction_status'] ?? 'pending'));
        $status = match ($transactionStatus) {
            'settlement', 'capture' => 'PAID',
            'expire' => 'EXPIRED',
            'cancel' => 'CANCELLED',
            'deny', 'failure' => 'FAILED',
            default => 'PENDING',
        };

        if ($status === 'PENDING' && $payment->status_pembayaran === 'PENDING') {
            return true;
        }

        app(DatabaseManager::class)->transaction(function () use ($booking, $payment, $verified, $status, $transactionStatus): void {
            $lockedBooking = Pemesanan::query()->whereKey($booking->id_pemesanan)->lockForUpdate()->firstOrFail();
            $lockedPayment = Pembayaran::query()->whereKey($payment->id_pembayaran)->lockForUpdate()->firstOrFail();

            if ($lockedBooking->status_pemesanan === 'CANCELLED' || $lockedPayment->status_pembayaran === 'CANCELLED' || $lockedPayment->status_pembayaran === 'PAID') {
                return;
            }

            $lockedPayment->update([
                'status_pembayaran' => $status,
                'transaction_status' => $transactionStatus,
                'transaction_id' => $verified['transaction_id'] ?? $payment->transaction_id,
                'payment_type' => $verified['payment_type'] ?? $payment->payment_type,
                'gross_amount' => $verified['gross_amount'] ?? $payment->gross_amount,
                'referensi_gateway' => $verified['transaction_id'] ?? $payment->referensi_gateway,
                'paid_at' => $status === 'PAID' ? now() : null,
                'waktu_pembayaran' => $status === 'PAID' ? now() : null,
            ]);
            $lockedBooking->update(['status_pemesanan' => $status]);
            if ($status === 'PAID') {
                app(BookingTicketService::class)->issue($lockedBooking->fresh());
            }
        });

        return true;
    }

    private function syncChangePaymentStatus(Pemesanan $booking, PerubahanPemesanan $change): bool
    {
        $payment = $change->pembayaran;
        if (! $payment?->order_id || $payment->status_pembayaran === 'PAID') {
            return true;
        }

        try {
            $verified = app(MidtransGateway::class)->verify($payment->order_id);
        } catch (\Throwable $exception) {
            Log::warning('Midtrans additional payment check failed.', ['order_id' => $payment->order_id, 'error' => $exception->getMessage()]);

            return false;
        }
        $transactionStatus = strtolower((string) ($verified['transaction_status'] ?? 'pending'));
        $status = match ($transactionStatus) {
            'settlement', 'capture' => 'PAID',
            'expire' => 'EXPIRED',
            'deny', 'cancel', 'failure' => 'FAILED',
            default => 'PENDING',
        };

        if ($status === 'PENDING' && $payment->status_pembayaran === 'PENDING') {
            return true;
        }

        $payment->update([
            'status_pembayaran' => $status,
            'transaction_status' => $transactionStatus,
            'transaction_id' => $verified['transaction_id'] ?? $payment->transaction_id,
            'payment_type' => $verified['payment_type'] ?? 'qris',
            'gross_amount' => $verified['gross_amount'] ?? $payment->gross_amount,
            'referensi_gateway' => $verified['transaction_id'] ?? $payment->referensi_gateway,
            'paid_at' => $status === 'PAID' ? now() : null,
            'waktu_pembayaran' => $status === 'PAID' ? now() : null,
        ]);
        $change->update(['status' => $status]);

        if ($status === 'PAID') {
            $this->applyChange($booking->fresh(['destinasi', 'detailPemesanan.jenisTiket']), $change->fresh(), [
                'status' => 'PAID',
                'method' => 'QRIS',
                'reference' => $payment->transaction_id,
            ]);
        }

        return true;
    }

    public function additionalQrisPayment(int $id, int $change): View|JsonResponse
    {
        $booking = $this->ownedBooking($id);
        $change = $this->ownedChange($booking, $change);
        $statusVerified = $this->syncChangePaymentStatus($booking, $change);
        $change->refresh()->load('pembayaran');
        if (request()->expectsJson()) {
            if (! $statusVerified) {
                return response()->json([
                    'message' => 'Status pembayaran belum dapat diverifikasi oleh Midtrans. Coba periksa koneksi server dan credential Midtrans.',
                ], 502);
            }

            if ($this->isApiRequest(request())) {
                return response()->json(['data' => $this->changePaymentData($booking, $change)]);
            }

            return response()->json(['status' => $change->status]);
        }
        abort_if($change->status === 'PAID', 422, 'Transaksi QRIS ini sudah selesai.');

        return view('customer.qris-payment', [
            'booking' => $booking,
            'payment' => $change->pembayaran,
            'change' => $change,
            'statusCheckFailed' => ! $statusVerified,
        ]);
    }

    public function ticket(int $id): View
    {
        $booking = $this->ownedBooking($id);
        $booking->expireTicketsIfPastVisitDate();
        $booking->load(['tiket.review', 'detailPemesanan.jenisTiket', 'pembayaran']);

        return view('customer.ticket', compact('booking'));
    }

    public function ticketPdf(int $id)
    {
        $booking = $this->ownedBooking($id);
        $booking->expireTicketsIfPastVisitDate();
        $booking->load(['destinasi', 'pembayaran', 'tiket', 'detailPemesanan.jenisTiket']);

        return Pdf::loadView('customer.ticket-pdf', compact('booking'))
            ->setPaper('a4')
            ->setOption(['isRemoteEnabled' => true])
            ->download('e-ticket-'.$booking->kode_booking.'.pdf');
    }

    private function ownedBooking(int $id): Pemesanan
    {
        return Pemesanan::query()
            ->where('id_pemesanan', $id)
            ->where('id_customer', auth('sanctum')->id() ?? session('jg_user_id'))
            ->with(['destinasi', 'detailPemesanan.jenisTiket', 'pembayaran', 'tiket'])
            ->firstOrFail();
    }

    private function isApiRequest(Request $request): bool
    {
        return $request->is('api/*');
    }

    /**
     * @return array{status: string, order_id: ?string, snap_token: ?string, checkout_url: ?string, qris_url: ?string, qris_image_url: ?string, qris_expires_at: ?string, nominal: ?float}
     */
    private function paymentData(?Pembayaran $payment): array
    {
        $snapToken = $payment?->snap_token;

        return [
            'status' => $payment?->status_pembayaran ?? 'PENDING',
            'order_id' => $payment?->order_id,
            'snap_token' => $snapToken,
            'checkout_url' => $snapToken === null ? null : app(MidtransGateway::class)->checkoutUrl($snapToken),
            'qris_url' => $payment?->qris_url,
            'qris_image_url' => $payment?->qris_url === null
                ? null
                : route('api.v1.customer.payments.qr-image', $payment->id_pemesanan),
            'qris_expires_at' => $payment?->qris_expires_at?->toIso8601String(),
            'nominal' => $payment === null ? null : (float) $payment->nominal,
        ];
    }

    /**
     * @return array{status: string, order_id: ?string, snap_token: ?string, checkout_url: ?string, qris_url: ?string, qris_image_url: ?string, qris_expires_at: ?string, nominal: float}
     */
    private function changePaymentData(Pemesanan $booking, PerubahanPemesanan $change): array
    {
        $payment = $change->pembayaran;

        return [
            'status' => $change->status,
            'order_id' => $payment?->order_id,
            'snap_token' => $payment?->snap_token,
            'checkout_url' => $payment?->snap_token === null ? null : app(MidtransGateway::class)->checkoutUrl($payment->snap_token),
            'qris_url' => $payment?->qris_url,
            'qris_image_url' => $payment?->qris_url === null
                ? null
                : route('api.v1.customer.change-payments.qr-image', [$booking->id_pemesanan, $change->id_perubahan]),
            'qris_expires_at' => $payment?->qris_expires_at?->toIso8601String(),
            'nominal' => (float) $change->nominal,
        ];
    }

    private function ownedChange(Pemesanan $booking, int $change): PerubahanPemesanan
    {
        return $booking->perubahan()->whereKey($change)->firstOrFail();
    }

    private function changePaymentStarted(PerubahanPemesanan $change): bool
    {
        $payment = $change->pembayaran;

        return filled($payment?->order_id)
            || filled($payment?->transaction_id)
            || filled($payment?->snap_token)
            || filled($payment?->qris_url);
    }

    private function ensureActivePaidBooking(Pemesanan $booking): void
    {
        abort_if($booking->pembayaran?->status_pembayaran !== 'PAID' || ! $booking->tiket()->where('status_tiket', 'ACTIVE')->exists(), 422, 'Perubahan hanya tersedia untuk tiket yang sudah dibayar dan masih aktif.');
    }

    private function changeData(PerubahanPemesanan $change): array
    {
        $data = $change->anggota_baru ?? [];

        return array_key_exists('anggota', $data) ? $data : ['tanggal_kunjungan' => null, 'anggota' => $data];
    }

    public function applyChange(Pemesanan $booking, PerubahanPemesanan $change, array $payment): void
    {
        app(DatabaseManager::class)->transaction(function () use ($booking, $change, $payment): void {
            $data = $this->changeData($change);
            $members = collect($booking->nama_anggota ?? [])->concat($data['anggota'] ?? [])->values()->all();
            $updates = ['nama_anggota' => $members];
            if (! empty($data['tanggal_kunjungan'])) {
                $updates['tanggal_kunjungan'] = $data['tanggal_kunjungan'];
            }
            if ((float) $change->nominal > 0) {
                $updates['total_harga'] = (float) $booking->total_harga + (float) $change->nominal;
            }
            $booking->update($updates);
            foreach (collect($data['anggota'] ?? [])->groupBy('id_jenis_tiket') as $typeId => $group) {
                $detail = $booking->detailPemesanan->firstWhere('id_jenis_tiket', $typeId);
                if ($detail) {
                    $detail->increment('jumlah', $group->count());
                    $detail->update(['subtotal' => (float) $detail->subtotal + $group->sum('harga')]);
                } else {
                    $booking->detailPemesanan()->create(['id_jenis_tiket' => $typeId, 'jumlah' => $group->count(), 'subtotal' => $group->sum('harga')]);
                }
            }
            $change->update(['status' => $payment['status']]);
            app(BookingTicketService::class)->issue($booking->fresh());
        });
    }
}
