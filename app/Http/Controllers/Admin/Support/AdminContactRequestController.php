<?php

namespace App\Http\Controllers\Admin\Support;

use App\Http\Controllers\Controller;
use App\Models\Support\ContactRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminContactRequestController extends Controller
{
    /**
     * Liste paginée et compteurs par type des demandes « Être recontacté ».
     *
     * GET /admin/contact-requests
     */
    public function index(Request $request): JsonResponse
    {
        $type = $request->query('type');

        $countsByType = ContactRequest::query()
            ->selectRaw('type, count(*) as count')
            ->groupBy('type')
            ->pluck('count', 'type')
            ->toArray();

        $totalCount = ContactRequest::count();

        $entries = ContactRequest::query()
            ->when($type, fn ($q) => $q->where('type', $type))
            ->latest()
            ->paginate((int) $request->query('per_page', 25));

        return response()->json([
            'success' => true,
            'summary' => [
                'total' => $totalCount,
                'counts' => $countsByType,
            ],
            'data' => $entries,
        ]);
    }

    /**
     * Exporte les demandes « Être recontacté » au format CSV téléchargeable.
     *
     * GET /admin/contact-requests/export
     */
    public function export(Request $request): StreamedResponse
    {
        $type = $request->query('type');
        $filename = 'contact-requests-'.($type ?: 'all').'-'.date('Y-m-d').'.csv';

        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ];

        return response()->stream(function () use ($type) {
            $handle = fopen('php://output', 'w');
            fprintf($handle, chr(0xEF).chr(0xBB).chr(0xBF));

            fputcsv($handle, [
                'ID',
                'Type',
                'Nom',
                'Contact',
                'Ville',
                'Quartier',
                'Nombre de biens',
                'Liens',
                'Message',
                'Langue',
                'Date',
            ], ';', '"', '');

            ContactRequest::query()
                ->when($type, fn ($q) => $q->where('type', $type))
                ->latest()
                ->chunk(200, function ($entries) use ($handle) {
                    foreach ($entries as $entry) {
                        fputcsv($handle, [
                            $entry->id,
                            $entry->type,
                            $entry->name,
                            $entry->contact,
                            $entry->city ?? '',
                            $entry->neighbourhood ?? '',
                            $entry->units_count ?? '',
                            is_array($entry->links) ? implode(' | ', $entry->links) : '',
                            $entry->message ?? '',
                            $entry->locale,
                            $entry->created_at?->toDateTimeString(),
                        ], ';', '"', '');
                    }
                });

            fclose($handle);
        }, 200, $headers);
    }
}
