<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UploadResource;
use App\Models\Upload;
use App\Models\Story;
use App\Models\Video;
use App\Services\CloudinaryUploadService;
use Cloudinary\Api\Exception\ApiError;
use Cloudinary\Exception\ConfigurationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use RuntimeException;
use Illuminate\Support\Facades\Storage;

/**
 * Upload controller.
 *
 * Entry point for moving user media into the platform. Small files stream
 * through /uploads; large files request a signed Cloudinary policy from
 * /uploads/presign and upload direct-to-Cloudinary, then hand back the URL.
 *
 * Routes: POST /uploads, POST /uploads/presign.
 * Frontend consumers: utils/upload.js (chunking + orchestration),
 * pages/Create.jsx, LivePreview.jsx, story creation.
 * Related: Upload model, UploadResource, CloudinaryUploadService.
 * See PROJECT_OVERVIEW.md §3.6 for the full data-flow map.
 */
class UploadController extends Controller
{
    private const MAX_SVGA_ARCHIVE_ENTRIES = 256;

    private const MAX_SVGA_UNCOMPRESSED_BYTES = 52428800;

    private const MAX_SVGA_SPEC_BYTES = 10485760;

    public function media(Upload $upload)
    {
        $isDiscoverableVideo = Video::query()->where('upload_id', $upload->id)->discoverable()->exists();
        $isActiveStory = Story::query()->where('upload_id', $upload->id)->active()->exists();
        abort_unless($isDiscoverableVideo || $isActiveStory, 404);

        if ($upload->disk === 'cloudinary') {
            return redirect()->away($upload->url);
        }

        abort_unless(Storage::disk($upload->disk)->exists($upload->path), 404);

        return response()->file(Storage::disk($upload->disk)->path($upload->path), [
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }

    public function store(Request $request, CloudinaryUploadService $cloudinaryUploadService): JsonResponse
    {
        if (! $request->hasFile('file')) {
            return $this->storeDirectUpload($request, $cloudinaryUploadService);
        }

        return $this->storeServerUpload($request, $cloudinaryUploadService);
    }

    public function presign(Request $request, CloudinaryUploadService $cloudinaryUploadService): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['required', 'in:image,gif,video'],
            'originalName' => ['required', 'string', 'max:255'],
        ]);

        try {
            $signedUpload = $cloudinaryUploadService->createDirectUploadSignature(
                $validated['type'],
                $request->user()?->id,
            );
        } catch (RuntimeException $exception) {
            report($exception);

            return response()->json([
                'message' => __('messages.upload.service_not_configured'),
                'errors' => [
                    'file' => [__('messages.upload.service_not_configured_detail')],
                ],
            ], 503);
        }

        return response()->json([
            'message' => __('messages.upload.presign_generated'),
            'data' => [
                'strategy' => 'client-direct-upload',
                'provider' => $signedUpload['provider'],
                'method' => 'POST',
                'endpoint' => $signedUpload['endpoint'],
                'fields' => $signedUpload['fields'],
                'resourceType' => $signedUpload['resource_type'],
            ],
        ]);
    }

    private function storeServerUpload(Request $request, CloudinaryUploadService $cloudinaryUploadService): JsonResponse
    {
        $extension = strtolower((string) ($request->file('file')?->getClientOriginalExtension() ?? ''));
        $isSvga = $extension === 'svga';
        $isLottie = in_array($extension, ['json', 'lottie'], true);

        $validated = $request->validate([
            'file' => match (true) {
                $isSvga => ['required', 'file', 'mimetypes:application/zip,application/x-zip-compressed,application/x-svga,application/octet-stream', 'max:10240'],
                $isLottie => ['required', 'file', 'mimetypes:application/json,text/plain,application/zip,application/octet-stream', 'max:10240'],
                default => ['required', 'file', 'mimetypes:image/jpeg,image/png,image/gif,video/mp4,video/quicktime,video/x-msvideo'],
            },
        ]);

        /** @var UploadedFile $file */
        $file = $validated['file'];

        if ($isSvga && ! $this->isValidSvgaFile($file)) {
            return response()->json([
                'message' => __('messages.upload.failed'),
                'errors' => [
                    'file' => [__('messages.upload.failed_detail')],
                ],
            ], 422);
        }

        if ($extension === 'json' && ! $this->isValidJsonFile($file)) {
            return response()->json([
                'message' => __('messages.upload.failed'),
                'errors' => [
                    'file' => [__('messages.upload.failed_detail')],
                ],
            ], 422);
        }

        $type = $isSvga ? 'svga' : $this->detectType($file);

        try {
            $uploadedMedia = $cloudinaryUploadService->upload($file, $type, $request->user()?->id);
        } catch (ConfigurationException $exception) {
            report($exception);

            return response()->json([
                'message' => __('messages.upload.service_not_configured'),
                'errors' => [
                    'file' => [__('messages.upload.service_not_configured_detail')],
                ],
            ], 503);
        } catch (ApiError|RuntimeException $exception) {
            report($exception);

            return response()->json([
                'message' => __('messages.upload.failed'),
                'errors' => [
                    'file' => [__('messages.upload.failed_detail')],
                ],
            ], 502);
        }

        $upload = Upload::create([
            'user_id' => $request->user()->id,
            'type' => $type,
            'disk' => $uploadedMedia['disk'],
            'path' => $uploadedMedia['path'],
            'original_name' => $file->getClientOriginalName(),
            'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
            'size' => $file->getSize() ?: 0,
            'processing_status' => $uploadedMedia['processing_status'] ?? 'completed',
            'width' => $uploadedMedia['width'] ?? null,
            'height' => $uploadedMedia['height'] ?? null,
            'duration' => $uploadedMedia['duration'] ?? null,
            'processed_url' => $uploadedMedia['processed_url'] ?? $uploadedMedia['url'] ?? null,
        ]);

        return response()->json([
            'message' => __('messages.upload.stored'),
            'data' => [
                'upload' => new UploadResource($upload),
            ],
        ], 201);
    }

    private function storeDirectUpload(Request $request, CloudinaryUploadService $cloudinaryUploadService): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['required', 'in:image,gif,video'],
            'path' => ['required', 'url', 'max:2048'],
            'originalName' => ['required', 'string', 'max:255'],
            'mimeType' => ['nullable', 'string', 'max:255'],
            'size' => ['nullable', 'integer', 'min:0'],
            'processingStatus' => ['nullable', 'in:processing,completed,failed'],
            'width' => ['nullable', 'integer', 'min:1'],
            'height' => ['nullable', 'integer', 'min:1'],
            'duration' => ['nullable', 'numeric', 'min:0'],
            'processedUrl' => ['nullable', 'url', 'max:2048'],
        ]);

        abort_unless(
            $cloudinaryUploadService->isManagedUrl($validated['path']),
            422,
            __('messages.upload.failed')
        );

        if (isset($validated['processedUrl'])) {
            abort_unless(
                $cloudinaryUploadService->isManagedUrl($validated['processedUrl']),
                422,
                __('messages.upload.failed')
            );
        }

        $upload = Upload::create([
            'user_id' => $request->user()->id,
            'type' => $validated['type'],
            'disk' => 'cloudinary',
            'path' => $validated['path'],
            'original_name' => $validated['originalName'],
            'mime_type' => $validated['mimeType'] ?? 'application/octet-stream',
            'size' => (int) ($validated['size'] ?? 0),
            'processing_status' => $validated['processingStatus'] ?? 'completed',
            'width' => $validated['width'] ?? null,
            'height' => $validated['height'] ?? null,
            'duration' => isset($validated['duration']) ? (float) $validated['duration'] : null,
            'processed_url' => $validated['processedUrl']
                ?? $cloudinaryUploadService->processedUrlFor($validated['path'], $validated['type']),
        ]);

        return response()->json([
            'message' => __('messages.upload.stored'),
            'data' => [
                'upload' => new UploadResource($upload),
            ],
        ], 201);
    }

    private function detectType(UploadedFile $file): string
    {
        $extension = strtolower((string) $file->getClientOriginalExtension());

        if (in_array($extension, ['json', 'lottie'], true)) {
            return 'lottie';
        }

        $mimeType = $file->getMimeType() ?: '';

        if ($extension === 'gif' || $mimeType === 'image/gif') {
            return 'gif';
        }

        if (str_starts_with($mimeType, 'image/')) {
            return 'image';
        }

        return 'video';
    }

    private function isValidJsonFile(UploadedFile $file): bool
    {
        $contents = @file_get_contents($file->getRealPath());

        if ($contents === false) {
            return false;
        }

        json_decode($contents);

        return json_last_error() === JSON_ERROR_NONE;
    }

    private function isValidSvgaFile(UploadedFile $file): bool
    {
        $path = $file->getRealPath();
        if (! is_string($path)) {
            return false;
        }

        $archive = new \ZipArchive();
        if ($archive->open($path, \ZipArchive::CHECKCONS) !== true) {
            return false;
        }

        try {
            if ($archive->numFiles < 1 || $archive->numFiles > self::MAX_SVGA_ARCHIVE_ENTRIES) {
                return false;
            }

            $spec = $archive->statName('movie.spec');
            if (
                ! is_array($spec)
                || (int) ($spec['size'] ?? 0) < 1
                || (int) $spec['size'] > self::MAX_SVGA_SPEC_BYTES
            ) {
                return false;
            }

            $specContents = $archive->getFromName('movie.spec');
            if (! is_string($specContents)) {
                return false;
            }

            $movieSpec = json_decode($specContents, true);
            $movie = is_array($movieSpec) ? ($movieSpec['movie'] ?? null) : null;
            $viewBox = is_array($movie) ? ($movie['viewBox'] ?? null) : null;
            $sprites = is_array($movieSpec) ? ($movieSpec['sprites'] ?? null) : null;
            $images = is_array($movieSpec) ? ($movieSpec['images'] ?? null) : null;
            if (
                json_last_error() !== JSON_ERROR_NONE
                || ! is_array($movie)
                || ! is_array($viewBox)
                || ! is_numeric($viewBox['width'] ?? null)
                || (float) $viewBox['width'] <= 0
                || ! is_numeric($viewBox['height'] ?? null)
                || (float) $viewBox['height'] <= 0
                || ! is_numeric($movie['fps'] ?? null)
                || (float) $movie['fps'] <= 0
                || ! is_numeric($movie['frames'] ?? null)
                || (int) $movie['frames'] <= 0
                || ! is_array($sprites)
                || $sprites === []
                || ! is_array($images)
            ) {
                return false;
            }

            $hasPlayableFrames = false;
            foreach ($sprites as $sprite) {
                if (! is_array($sprite) || ! is_array($sprite['frames'] ?? null)) {
                    return false;
                }

                $hasPlayableFrames = $hasPlayableFrames || $sprite['frames'] !== [];
            }
            if (! $hasPlayableFrames) {
                return false;
            }

            $uncompressedBytes = 0;
            for ($index = 0; $index < $archive->numFiles; $index++) {
                $entry = $archive->statIndex($index);
                if (! is_array($entry) || ! is_string($entry['name'] ?? null)) {
                    return false;
                }

                $entryName = str_replace('\\', '/', $entry['name']);
                if (
                    str_starts_with($entryName, '/')
                    || preg_match('#^[A-Za-z]:/#', $entryName) === 1
                    || preg_match('#(^|/)\.\.(/|$)#', $entryName) === 1
                ) {
                    return false;
                }

                $uncompressedBytes += (int) ($entry['size'] ?? 0);
                if ($uncompressedBytes > self::MAX_SVGA_UNCOMPRESSED_BYTES) {
                    return false;
                }
            }

            foreach ($images as $key => $imageName) {
                if (! is_string($imageName) || $imageName === '') {
                    return false;
                }

                $normalizedImageName = str_replace('\\', '/', $imageName);
                if (
                    str_starts_with($normalizedImageName, '/')
                    || preg_match('#^[A-Za-z]:/#', $normalizedImageName) === 1
                    || preg_match('#(^|/)\.\.(/|$)#', $normalizedImageName) === 1
                    || str_contains($normalizedImageName, "\0")
                ) {
                    return false;
                }

                $imagePath = $normalizedImageName.'.png';
                $imageStat = $archive->statName($imagePath);
                if (! is_array($imageStat) || (int) ($imageStat['size'] ?? 0) < 8) {
                    return false;
                }

                $imageStream = $archive->getStream($imagePath);
                if (! is_resource($imageStream)) {
                    return false;
                }
                try {
                    if (fread($imageStream, 8) !== "\x89PNG\r\n\x1a\n") {
                        return false;
                    }
                } finally {
                    fclose($imageStream);
                }
            }

            return true;
        } finally {
            $archive->close();
        }
    }
}