<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class StorageProxyController extends Controller
{
    /**
     * Handle the incoming request.
     */
    public function __invoke(string $path): StreamedResponse
    {
        $decodedPath = rawurldecode($path);

        $normalizedPath = str_replace('\\', '/', $decodedPath);
        $normalizedPath = preg_replace('#/{2,}#', '/', $normalizedPath);
        $normalizedPath = ltrim($normalizedPath, '/');

        if ($this->isInvalidPath($normalizedPath)) {
            abort(404);
        }

        $disk = Storage::disk('public');

        if (! $disk->exists($normalizedPath)) {
            abort(404);
        }

        $stream = $disk->readStream($normalizedPath);

        if (! $stream) {
            abort(404);
        }

        $mimeType = $disk->mimeType($normalizedPath) ?: 'application/octet-stream';
        $contentLength = $this->safeDiskCall(fn () => $disk->size($normalizedPath));
        $lastModified = $this->safeDiskCall(fn () => $disk->lastModified($normalizedPath));

        $headers = [
            'Content-Type' => $mimeType,
            'Content-Disposition' => 'inline; filename="'.basename($normalizedPath).'"',
        ];

        if (is_int($contentLength)) {
            $headers['Content-Length'] = (string) $contentLength;
        }

        if (is_int($lastModified)) {
            $headers['Last-Modified'] = gmdate('D, d M Y H:i:s', $lastModified).' GMT';
        }

        $headers['Cache-Control'] = 'public, max-age=31536000';

        return Response::stream(function () use ($stream) {
            fpassthru($stream);

            if (is_resource($stream)) {
                fclose($stream);
            }
        }, 200, $headers);
    }

    private function isInvalidPath(string $path): bool
    {
        $segments = explode('/', $path);

        foreach ($segments as $segment) {
            if ($segment === '..') {
                return true;
            }
        }

        return str_contains($path, "\0");
    }

    private function safeDiskCall(callable $callback): ?int
    {
        try {
            $result = $callback();

            return is_numeric($result) ? (int) $result : null;
        } catch (\Throwable $exception) {
            return null;
        }
    }
}
