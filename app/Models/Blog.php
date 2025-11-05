<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class Blog extends Model
{
    use HasFactory;

    protected $fillable = [
        'title',
        'slug',
        'excerpt',
        'content',
        'category_id',
        'thumbnail',
        'views',
        'likes',
        'published_at',
        'is_featured',
        'reading_time',
        'metadata',
        'media_type',
        'video_path',
        'external_video_url',
        'meta_title',
        'meta_description',
        'meta_keywords',
        'canonical_url',
        'og_title',
        'og_description',
        'og_image',
    ];

    protected $casts = [
        'published_at' => 'datetime',
        'is_featured' => 'boolean',
        'metadata' => 'array',
        'media_type' => 'string',
    ];

    protected $appends = [
        'thumbnail_url',
        'video_stream_url',
        'video_embed_url',
        'og_image_url',
        'is_video',
    ];

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function likes()
    {
        return $this->hasMany(Like::class);
    }

    public function getThumbnailUrlAttribute(): ?string
    {
        return $this->resolvePublicAssetUrl($this->thumbnail);
    }

    public function getVideoStreamUrlAttribute(): ?string
    {
        if ($this->external_video_url) {
            return $this->isStreamableFileUrl($this->external_video_url)
                ? $this->external_video_url
                : null;
        }

        return $this->resolvePublicAssetUrl($this->video_path);
    }

    public function getVideoEmbedUrlAttribute(): ?string
    {
        if (! $this->external_video_url || $this->isStreamableFileUrl($this->external_video_url)) {
            return null;
        }

        $url = $this->external_video_url;

        if (Str::contains($url, ['youtube.com', 'youtu.be'])) {
            if (preg_match('/(youtu\.be\/|v=)([^&]+)/', $url, $matches)) {
                $videoId = $matches[2];
            } elseif (preg_match('/embed\/([^?]+)/', $url, $matches)) {
                $videoId = $matches[1];
            } else {
                $videoId = null;
            }

            return $videoId ? 'https://www.youtube.com/embed/'.$videoId : $url;
        }

        if (Str::contains($url, 'vimeo.com')) {
            if (preg_match('/vimeo\.com\/(\d+)/', $url, $matches)) {
                return 'https://player.vimeo.com/video/'.$matches[1];
            }
        }

        return $url;
    }

    public function getOgImageUrlAttribute(): ?string
    {
        return $this->resolvePublicAssetUrl($this->og_image, $this->thumbnail_url);
    }

    public function getIsVideoAttribute(): bool
    {
        return $this->media_type === 'video';
    }

    public function isVideo(): bool
    {
        return $this->getIsVideoAttribute();
    }

    public function scopeFeatured($query)
    {
        return $query->where('is_featured', true);
    }

    public function scopePublished($query)
    {
        return $query->where(function ($query) {
            $query->whereNull('published_at')
                ->orWhere('published_at', '<=', now());
        });
    }

    protected function resolvePublicAssetUrl(?string $value, ?string $fallback = null): ?string
    {
        if (! $value) {
            return $fallback;
        }

        if (Str::startsWith($value, ['http://', 'https://', '//'])) {
            return $value;
        }

        $normalizedOriginalPath = $this->normalizeRelativePath($value);

        if ($normalizedOriginalPath === '') {
            return $fallback;
        }

        if (File::exists(public_path($normalizedOriginalPath))) {
            return asset($normalizedOriginalPath);
        }

        $storagePath = $this->stripPublicStoragePrefixes($normalizedOriginalPath);

        if ($storagePath === '') {
            return $fallback;
        }

        $publicDiskPath = 'storage/'.$storagePath;

        if (File::exists(public_path($publicDiskPath))) {
            return asset($publicDiskPath);
        }

        $disk = Storage::disk('public');

        if ($this->diskHasFile($disk, $storagePath)) {
            if (Route::has('storage.proxy')) {
                return $this->buildStorageProxyUrl($storagePath);
            }

            $diskUrl = $this->normalizeDiskUrl($this->getDiskUrl($disk, $storagePath));

            if ($diskUrl) {
                return $diskUrl;
            }
        }

        if (Str::startsWith($normalizedOriginalPath, 'storage/')) {
            return asset($normalizedOriginalPath);
        }

        return $fallback;
    }

    protected function normalizeRelativePath(string $path): string
    {
        $normalized = str_replace('\\', '/', $path);
        $normalized = preg_replace('#/{2,}#', '/', $normalized) ?: '';
        $normalized = ltrim($normalized, '/');

        return $normalized;
    }

    protected function stripPublicStoragePrefixes(string $path): string
    {
        $prefixes = [
            'storage/app/public/',
            'app/public/',
            'public/',
            'storage/',
        ];

        $stripped = $path;

        do {
            $original = $stripped;

            foreach ($prefixes as $prefix) {
                if (Str::startsWith($stripped, $prefix)) {
                    $stripped = substr($stripped, strlen($prefix));
                    $stripped = ltrim($stripped, '/');
                }
            }
        } while ($stripped !== $original);

        return $stripped;
    }

    protected function diskHasFile($disk, string $path): bool
    {
        try {
            return $disk->exists($path);
        } catch (\Throwable $exception) {
            return false;
        }
    }

    protected function getDiskUrl($disk, string $path): ?string
    {
        try {
            return $disk->url($path);
        } catch (\Throwable $exception) {
            return null;
        }
    }

    protected function normalizeDiskUrl(?string $url): ?string
    {
        if (! $url) {
            return null;
        }

        $url = str_replace('\\', '/', $url);

        if (Str::startsWith($url, ['http://', 'https://', '//'])) {
            return $url;
        }

        return url('/'.ltrim($url, '/'));
    }

    protected function buildStorageProxyUrl(string $storagePath): string
    {
        $segments = array_map('rawurlencode', array_filter(explode('/', $storagePath), static fn ($segment) => $segment !== ''));
        $encodedPath = implode('/', $segments);

        return url('/storage/'.ltrim($encodedPath, '/'));
    }

    protected function isStreamableFileUrl(string $url): bool
    {
        if (! filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        $path = parse_url($url, PHP_URL_PATH) ?? '';

        if (! $path) {
            return false;
        }

        $extensions = ['.mp4', '.webm', '.ogg', '.ogv', '.mov', '.m4v', '.m3u8'];

        $path = strtolower($path);

        foreach ($extensions as $extension) {
            if (str_ends_with($path, $extension)) {
                return true;
            }
        }

        return false;
    }
}
