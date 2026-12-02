<?php

namespace App\Http\Controllers;

use App\Models\Artikel;
use App\Models\DestinasiWisata;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

class PublicController extends Controller
{
    /**
     * Menyiapkan destinasi unggulan, titik peta, dan artikel terbaru untuk beranda.
     */
    public function home(): View
    {
        $hasDestinationTable = Schema::hasTable('destinasi_wisata');
        $hasArticleTable = Schema::hasTable('artikel');

        return view('welcome', [
            'destinations' => $hasDestinationTable
                ? DestinasiWisata::query()->where('status_aktif', 'aktif')->with(['galeri', 'jenisTiket'])->withAvg('review', 'rating')->latest('id_destinasi')->take(6)->get()
                : collect(),
            'mapDestinations' => $hasDestinationTable
                ? DestinasiWisata::query()
                    ->where('status_aktif', 'aktif')
                    ->whereNotNull('latitude')
                    ->whereNotNull('longitude')
                    ->latest('id_destinasi')
                    ->get(['id_destinasi', 'nama_wisata', 'kategori', 'alamat', 'latitude', 'longitude'])
                    ->map(fn (DestinasiWisata $destination): array => [
                        'name' => $destination->nama_wisata,
                        'category' => $destination->kategori,
                        'address' => $destination->alamat,
                        'latitude' => (float) $destination->latitude,
                        'longitude' => (float) $destination->longitude,
                        'url' => route('destinations.show', $destination->id_destinasi),
                    ])
                    ->values()
                : collect(),
            'articles' => $hasArticleTable
                ? Artikel::query()->where('status', 'PUBLISHED')->latest('tanggal_publikasi')->latest('id_artikel')->take(3)->get()
                : collect(),
        ]);
    }

    public function about(): View
    {
        return view('public.about');
    }

    /**
     * Mencari destinasi aktif berdasarkan kata kunci dan kategori.
     */
    public function destinations(Request $request): View
    {
        $query = trim((string) $request->query('q', ''));
        $category = trim((string) $request->query('kategori', ''));
        $destinations = Schema::hasTable('destinasi_wisata')
            ? DestinasiWisata::query()
                ->where('status_aktif', 'aktif')
                ->with(['jenisTiket', 'galeri'])
                ->when($query !== '', fn ($builder) => $builder->where(function ($search) use ($query): void {
                    $search->where('nama_wisata', 'like', '%'.$query.'%')
                        ->orWhere('alamat', 'like', '%'.$query.'%')
                        ->orWhere('deskripsi', 'like', '%'.$query.'%');
                }))
                ->when($category !== '', fn ($builder) => $builder->where('kategori', $category))
                ->latest('id_destinasi')
                ->paginate(9)
                ->withQueryString()
            : collect();

        return view('public.destinations', [
            'destinations' => $destinations,
        ]);
    }

    public function destination(int $id): View|RedirectResponse
    {
        abort_unless(Schema::hasTable('destinasi_wisata'), 404);
        $destination = DestinasiWisata::query()->with(['fasilitas', 'galeri', 'jenisTiket', 'review.customer'])->findOrFail($id);

        if ($destination->status_aktif !== 'aktif') {
            return redirect()->route('destinations.index')->with('warning', 'Destinasi '.$destination->nama_wisata.' sedang dinonaktifkan dan detailnya tidak dapat dibuka.');
        }

        return view('public.destination-detail', [
            'destination' => $destination,
        ]);
    }

    public function articles(): View
    {
        return view('public.articles', [
            'articles' => Schema::hasTable('artikel') ? Artikel::where('status', 'PUBLISHED')->latest('tanggal_publikasi')->paginate(9) : collect(),
        ]);
    }

    public function article(int $id): View
    {
        abort_unless(Schema::hasTable('artikel'), 404);

        return view('public.article-detail', ['article' => Artikel::where('status', 'PUBLISHED')->findOrFail($id)]);
    }
}
