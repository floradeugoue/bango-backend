<?php

namespace App\Http\Controllers\Admin\Support;

use App\Http\Controllers\Controller;
use App\Models\Support\ContactMessage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminContactMessageController extends Controller
{
    /**
     * Liste paginée et compteurs par sujet des messages de contact du site.
     *
     * GET /api/admin/contact-messages
     */
    public function index(Request $request): JsonResponse
    {
        $topic = $request->query('topic');

        $countsByTopic = ContactMessage::query()
            ->selectRaw('topic, count(*) as count')
            ->groupBy('topic')
            ->pluck('count', 'topic')
            ->toArray();

        $totalCount = ContactMessage::count();

        $entries = ContactMessage::query()
            ->when($topic, fn ($q) => $q->where('topic', $topic))
            ->latest()
            ->paginate((int) $request->query('per_page', 25));

        return response()->json([
            'success' => true,
            'summary' => [
                'total' => $totalCount,
                'counts' => $countsByTopic,
            ],
            'data' => $entries,
        ]);
    }

    /**
     * Exporte les messages de contact au format CSV téléchargeable.
     *
     * GET /api/admin/contact-messages/export
     */
    public function export(Request $request): StreamedResponse
    {
        $topic = $request->query('topic');
        $filename = 'contact-messages-'.($topic ?: 'all').'-'.date('Y-m-d').'.csv';

        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ];

        return response()->stream(function () use ($topic) {
            $handle = fopen('php://output', 'w');
            fprintf($handle, chr(0xEF).chr(0xBB).chr(0xBF));

            fputcsv($handle, [
                'ID',
                'Sujet',
                'Nom',
                'E-mail',
                'Destinataire',
                'Message',
                'Langue',
                'Date',
            ], ';', '"', '');

            ContactMessage::query()
                ->when($topic, fn ($q) => $q->where('topic', $topic))
                ->latest()
                ->chunk(200, function ($entries) use ($handle) {
                    foreach ($entries as $entry) {
                        fputcsv($handle, [
                            $entry->id,
                            $entry->topic,
                            $entry->name,
                            $entry->email,
                            $entry->recipient_email,
                            $entry->message,
                            $entry->locale,
                            $entry->created_at?->toDateTimeString(),
                        ], ';', '"', '');
                    }
                });

            fclose($handle);
        }, 200, $headers);
    }
}
