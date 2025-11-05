<?php

namespace Tests\Feature;

use App\Models\Blog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BlogMediaUrlTest extends TestCase
{
    use RefreshDatabase;

    private const MEDIA_PREFIX = 'testing/blog-media';

    protected function setUp(): void
    {
        parent::setUp();

        $this->cleanupTestMedia();
    }

    protected function tearDown(): void
    {
        $this->cleanupTestMedia();

        parent::tearDown();
    }

    public function test_local_public_media_returns_asset_urls(): void
    {
        $thumbnail = self::MEDIA_PREFIX.'/thumbnails/local.jpg';
        $ogImage = self::MEDIA_PREFIX.'/og/local-og.jpg';
        $video = self::MEDIA_PREFIX.'/videos/local.mp4';

        $this->createFileOnPublicDisk($thumbnail, 'thumbnail-content', true);
        $this->createFileOnPublicDisk($ogImage, 'og-content', true);
        $this->createFileOnPublicDisk($video, 'video-content', true);

        $blog = Blog::create([
            'title' => 'Local Asset Blog',
            'slug' => 'local-asset-blog-'.uniqid(),
            'content' => '<p>Local asset content</p>',
            'thumbnail' => $thumbnail,
            'og_image' => 'storage/app/public/'.$ogImage,
            'video_path' => 'public/'.$video,
            'media_type' => 'video',
            'published_at' => now(),
        ]);

        $expectedThumbnail = asset('storage/'.$thumbnail);
        $expectedOgImage = asset('storage/'.$ogImage);
        $expectedVideo = asset('storage/'.$video);

        $this->assertSame($expectedThumbnail, $blog->thumbnail_url);
        $this->assertSame($expectedOgImage, $blog->og_image_url);
        $this->assertSame($expectedVideo, $blog->video_stream_url);

        $markup = Blade::render(
            '<img src="{{ $blog->thumbnail_url }}" alt="thumb">'.
            '<meta property="og:image" content="{{ $blog->og_image_url }}">'.
            '<video src="{{ $blog->video_stream_url }}"></video>',
            ['blog' => $blog]
        );

        $this->assertStringContainsString('src="'.$expectedThumbnail.'"', $markup);
        $this->assertStringContainsString('content="'.$expectedOgImage.'"', $markup);
        $this->assertStringContainsString('src="'.$expectedVideo.'"', $markup);
    }

    public function test_proxy_urls_are_used_when_public_assets_are_missing(): void
    {
        $thumbnail = self::MEDIA_PREFIX.'/thumbnails/proxy.jpg';
        $ogImage = self::MEDIA_PREFIX.'/og/proxy.jpg';
        $video = self::MEDIA_PREFIX.'/videos/proxy.mp4';

        $this->createFileOnPublicDisk($thumbnail, 'proxy-thumb', false);
        $this->createFileOnPublicDisk($ogImage, 'proxy-og', false);
        $this->createFileOnPublicDisk($video, 'proxy-video', false);

        $blog = Blog::create([
            'title' => 'Proxy Blog',
            'slug' => 'proxy-blog-'.uniqid(),
            'content' => '<p>Proxy content</p>',
            'thumbnail' => $thumbnail,
            'og_image' => $ogImage,
            'video_path' => $video,
            'media_type' => 'video',
            'published_at' => now(),
        ]);

        $expectedThumbnail = $this->expectedProxyUrl($thumbnail);
        $expectedOgImage = $this->expectedProxyUrl($ogImage);
        $expectedVideo = $this->expectedProxyUrl($video);

        $this->assertSame($expectedThumbnail, $blog->thumbnail_url);
        $this->assertSame($expectedOgImage, $blog->og_image_url);
        $this->assertSame($expectedVideo, $blog->video_stream_url);

        $markup = Blade::render(
            '<img src="{{ $blog->thumbnail_url }}">'.
            '<meta property="og:image" content="{{ $blog->og_image_url }}">'.
            '<video src="{{ $blog->video_stream_url }}"></video>',
            ['blog' => $blog]
        );

        $this->assertStringContainsString('src="'.$expectedThumbnail.'"', $markup);
        $this->assertStringContainsString('content="'.$expectedOgImage.'"', $markup);
        $this->assertStringContainsString('src="'.$expectedVideo.'"', $markup);
    }

    public function test_storage_proxy_streams_public_disk_files_with_headers(): void
    {
        $video = self::MEDIA_PREFIX.'/videos/stream.mp4';

        $this->createFileOnPublicDisk($video, 'stream-payload', false);

        $response = $this->get('/storage/'.$video);

        $response->assertOk();
        $response->assertHeader('Content-Type');
        $response->assertHeader('Content-Disposition', 'inline; filename="stream.mp4"');
        $response->assertHeader('Cache-Control', 'public, max-age=31536000');
        $this->assertSame('stream-payload', $response->streamedContent());
    }

    public function test_external_thumbnail_url_is_returned_unchanged(): void
    {
        $blog = new Blog([
            'title' => 'External Thumbnail',
            'slug' => 'external-thumb-'.uniqid(),
            'content' => '<p>External</p>',
            'thumbnail' => 'https://cdn.example.com/image.png',
        ]);

        $this->assertSame('https://cdn.example.com/image.png', $blog->thumbnail_url);
    }

    private function cleanupTestMedia(): void
    {
        File::deleteDirectory(storage_path('app/public/'.self::MEDIA_PREFIX));
        File::deleteDirectory(public_path('storage/'.self::MEDIA_PREFIX));
    }

    private function createFileOnPublicDisk(string $path, string $contents, bool $exposeToPublic): void
    {
        Storage::disk('public')->put($path, $contents);

        if (! $exposeToPublic) {
            File::delete(public_path('storage/'.$path));

            return;
        }

        $publicPath = public_path('storage/'.$path);
        File::ensureDirectoryExists(dirname($publicPath));
        File::put($publicPath, $contents);
    }

    private function expectedProxyUrl(string $path): string
    {
        $segments = array_map('rawurlencode', array_filter(explode('/', $path), static fn ($segment) => $segment !== ''));
        $encoded = implode('/', $segments);

        return url('/storage/'.$encoded);
    }
}
