<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Pemesanan;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

class CustomerDashboardController extends Controller
{
    /**
     * Menampilkan pesanan, tiket, riwayat, dan profil milik customer yang login.
     */
    public function orders(?string $filter = null): View
    {
        $filter ??= 'all';
        Pemesanan::expirePendingPayments();
        Pemesanan::expireTicketsPastVisitDate();
        $orders = Pemesanan::with(['destinasi', 'tiket', 'pembayaran'])
            ->where('id_customer', session('jg_user_id'))
            ->when($filter === 'active', fn ($query) => $query->whereHas('tiket', fn ($tickets) => $tickets->where('status_tiket', 'ACTIVE')))
            ->when($filter === 'history', fn ($query) => $query->whereHas('tiket', fn ($tickets) => $tickets->whereIn('status_tiket', ['USED', 'EXPIRED'])))
            ->latest('tanggal_pemesanan')
            ->paginate(10);

        return view('customer.orders', compact('orders', 'filter'));
    }

    public function activeTickets(): View
    {
        return $this->orders('active');
    }

    public function ticketHistory(): View
    {
        return $this->orders('history');
    }

    public function profile(): View
    {
        abort_unless(Schema::hasTable('customer') && session()->has('jg_user_id'), 401, 'Sesi customer tidak ditemukan. Silakan login kembali.');

        return view('customer.profile', ['customer' => Customer::where('id_customer', session('jg_user_id'))->firstOrFail()]);
    }

    public function updateProfile(Request $request): RedirectResponse
    {
        $customer = $this->getAuthenticatedCustomer();
        $data = $request->validate(
            $this->profileValidationRules($customer),
            $this->profileValidationMessages()
        );

        $customer->update($this->prepareProfileData($data));
        $request->session()->put('jg_user_name', $customer->nama);

        return back()->with('success', 'Profil berhasil diperbarui.');
    }

    private function getAuthenticatedCustomer(): Customer
    {
        abort_unless(
            Schema::hasTable('customer') && session()->has('jg_user_id'),
            401,
            'Sesi customer tidak ditemukan. Silakan login kembali.'
        );

        return Customer::where('id_customer', session('jg_user_id'))->firstOrFail();
    }

    private function profileValidationRules(Customer $customer): array
    {
        return [
            'nama' => ['required', 'string', 'max:100', 'regex:/^[\p{L}\s]+$/u'],
            'email' => ['required', 'email', 'max:150', 'regex:/@gmail\.com$/i', 'unique:customer,email,'.$customer->id_customer.',id_customer'],
            'no_hp' => [
                'nullable',
                'regex:/^(?:[0-9]{10,12}|\+[0-9]{10,15})$/',
                'unique:customer,no_hp,'.$customer->id_customer.',id_customer',
            ],
            'password' => ['nullable', 'string', 'min:8', 'confirmed'],
        ];
    }

    private function profileValidationMessages(): array
    {
        return [
            'nama.regex' => 'Nama hanya boleh berisi huruf dan spasi.',
            'email.regex' => 'Email harus menggunakan alamat @gmail.com.',
            'no_hp.regex' => 'Gunakan 10-12 digit lokal atau awali + untuk nomor internasional (maksimal 15 digit).',
            'no_hp.unique' => 'Nomor telepon tersebut sudah digunakan oleh customer lain.',
        ];
    }

    private function prepareProfileData(array $data): array
    {
        if (! empty($data['password'])) {
            $data['password'] = Hash::make($data['password']);
        } else {
            unset($data['password']);
        }

        return $data;
    }
}
