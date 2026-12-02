<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Data destinasi beserta aturan kuota, jam operasional, dan relasi wisatanya.
 */
class DestinasiWisata extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $table = 'destinasi_wisata';

    protected $primaryKey = 'id_destinasi';

    protected $fillable = ['id_superadmin', 'nama_wisata', 'foto_utama', 'deskripsi', 'kategori', 'latitude', 'longitude', 'alamat', 'jam_operasional', 'status_aktif', 'kuota_harian_aktif', 'kuota_harian'];

    protected $casts = ['latitude' => 'decimal:7', 'longitude' => 'decimal:7', 'kuota_harian' => 'integer'];

    public function setStatusAktifAttribute(bool|string|null $value): void
    {
        $this->attributes['status_aktif'] = filter_var($value, FILTER_VALIDATE_BOOLEAN) || $value === 'aktif' ? 'aktif' : 'nonaktif';
    }

    public function setKuotaHarianAktifAttribute(bool|string|null $value): void
    {
        $this->attributes['kuota_harian_aktif'] = filter_var($value, FILTER_VALIDATE_BOOLEAN) || $value === 'aktif' ? 'aktif' : 'nonaktif';
    }

    public function superAdmin(): BelongsTo
    {
        return $this->belongsTo(SuperAdmin::class, 'id_superadmin');
    }

    public function fasilitas(): HasMany
    {
        return $this->hasMany(Fasilitas::class, 'id_destinasi');
    }

    public function galeri(): HasMany
    {
        return $this->hasMany(GaleriDestinasi::class, 'id_destinasi');
    }

    public function jenisTiket(): HasMany
    {
        return $this->hasMany(JenisTiket::class, 'id_destinasi');
    }

    public function adminPariwisata(): HasMany
    {
        return $this->hasMany(AdminPariwisata::class, 'id_destinasi');
    }

    public function pemesanan(): HasMany
    {
        return $this->hasMany(Pemesanan::class, 'id_destinasi');
    }

    public function review(): HasMany
    {
        return $this->hasMany(Review::class, 'id_destinasi');
    }

    /**
     * Jumlah tiket dari pesanan lunas pada tanggal kunjungan tertentu.
     */
    public function bookedTicketsForDate(string $date): int
    {
        return (int) DetailPemesanan::query()
            ->whereHas('pemesanan', function ($query) use ($date): void {
                $query->where('id_destinasi', $this->id_destinasi)
                    ->whereDate('tanggal_kunjungan', $date)
                    ->where('status_pemesanan', 'PAID');
            })
            ->sum('jumlah');
    }

    public function closingTime(): ?string
    {
        $raw = trim((string) $this->jam_operasional);

        if ($raw === '') {
            return null;
        }

        if (preg_match('/\d{1,2}:\d{2}\s*-\s*(\d{1,2}:\d{2})/i', $raw, $matches) === 1) {
            return $matches[1];
        }

        return null;
    }

    public function openingTime(): ?string
    {
        $raw = trim((string) $this->jam_operasional);

        if ($raw === '') {
            return null;
        }

        if (preg_match('/(\d{1,2}:\d{2})\s*-\s*\d{1,2}:\d{2}/i', $raw, $matches) === 1) {
            return $matches[1];
        }

        return null;
    }

    /**
     * Memeriksa apakah waktu sekarang berada di dalam jam operasional destinasi.
     */
    public function isOpenAt(Carbon $dateTime): bool
    {
        $openingTime = $this->openingTime();
        $closingTime = $this->closingTime();
        if ($openingTime === null || $closingTime === null) {
            return false;
        }

        $openingDateTime = $dateTime->copy()->setTimeFromTimeString($openingTime);
        $closingDateTime = $dateTime->copy()->setTimeFromTimeString($closingTime);

        return $dateTime->greaterThanOrEqualTo($openingDateTime)
            && $dateTime->lessThan($closingDateTime);
    }

    public function closingDateTime(Carbon $date): ?Carbon
    {
        $closingTime = $this->closingTime();

        return $closingTime === null
            ? null
            : $date->copy()->setTimeFromTimeString($closingTime);
    }

    public function isClosedAt(Carbon $dateTime): bool
    {
        $closingDateTime = $this->closingDateTime($dateTime);

        return $closingDateTime !== null && $dateTime->greaterThanOrEqualTo($closingDateTime);
    }
}
