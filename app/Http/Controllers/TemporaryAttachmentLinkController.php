<?php

namespace App\Http\Controllers;

use App\Services\Storage\AttachmentStorageService;
use App\Services\Storage\TemporaryAttachmentLinkService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class TemporaryAttachmentLinkController extends Controller
{
    public function show(): Response
    {
        return response()->view('attachments.temporary-download')->header('Cache-Control', 'private, no-store');
    }

    public function download(Request $request, TemporaryAttachmentLinkService $links, AttachmentStorageService $storage): Response
    {
        $token = $request->input('token');
        $attachment = is_string($token) ? $links->resolve($token) : null;
        if (! $attachment) {
            return response()->view('attachments.temporary-download', ['unavailable' => true], 404)
                ->header('Cache-Control', 'private, no-store');
        }

        try {
            if (! $storage->exists($attachment)) {
                return response()->view('attachments.temporary-download', ['unavailable' => true], 404)
                    ->header('Cache-Control', 'private, no-store');
            }

            return redirect()->away($links->downloadUrl($attachment), 303)
                ->header('Cache-Control', 'private, no-store');
        } catch (Throwable) {
            // Do not log bearer tokens, signed URLs, storage keys or provider exceptions.
            return response()->view('attachments.temporary-download', ['unavailable' => true], 503)
                ->header('Cache-Control', 'private, no-store');
        }
    }
}
