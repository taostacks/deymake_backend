<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\CloudinaryUploadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SvgaUploadTest extends TestCase
{
    use RefreshDatabase;

    public function test_valid_svga_upload_is_stored_as_a_public_raw_asset(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        [$path, $file] = $this->makeSvgaUpload();
        $publicUrl = 'https://res.cloudinary.com/demo/raw/upload/v1780000000/deymake/uploads/animations/svga/user-'.$user->id.'/gift.svga';

        $this->partialMock(CloudinaryUploadService::class, function ($mock) use ($user, $publicUrl): void {
            $mock->shouldReceive('upload')
                ->once()
                ->withArgs(fn ($file, $type, $userId): bool => $file instanceof UploadedFile && $type === 'svga' && $userId === $user->id)
                ->andReturn([
                    'disk' => 'cloudinary',
                    'path' => $publicUrl,
                    'url' => $publicUrl,
                    'processed_url' => $publicUrl,
                    'processing_status' => 'completed',
                ]);
        });

        try {
            $this->postJson('/api/uploads', ['file' => $file])
                ->assertCreated()
                ->assertJsonPath('data.upload.type', 'svga')
                ->assertJsonPath('data.upload.url', $publicUrl)
                ->assertJsonPath('data.upload.processedUrl', $publicUrl);
        } finally {
            @unlink($path);
        }

        $this->assertDatabaseHas('uploads', [
            'user_id' => $user->id,
            'type' => 'svga',
            'disk' => 'cloudinary',
            'path' => $publicUrl,
            'processed_url' => $publicUrl,
        ]);
    }

    public function test_valid_svga_upload_accepts_platform_specific_detected_mime(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        [$path] = $this->makeSvgaUpload();
        $file = new class($path, 'gift.svga', 'application/octet-stream', UPLOAD_ERR_OK, true) extends UploadedFile
        {
            public function getMimeType(): ?string
            {
                return 'application/vnd.example-svga';
            }
        };
        $publicUrl = 'https://res.cloudinary.com/demo/raw/upload/gift.svga';

        $this->partialMock(CloudinaryUploadService::class, function ($mock) use ($publicUrl): void {
            $mock->shouldReceive('upload')
                ->once()
                ->andReturn([
                    'disk' => 'cloudinary',
                    'path' => $publicUrl,
                    'url' => $publicUrl,
                    'processed_url' => $publicUrl,
                    'processing_status' => 'completed',
                ]);
        });

        try {
            $this->postJson('/api/uploads', ['file' => $file])
                ->assertCreated()
                ->assertJsonPath('data.upload.type', 'svga')
                ->assertJsonPath('data.upload.url', $publicUrl);
        } finally {
            @unlink($path);
        }
    }

    public function test_valid_zlib_protobuf_svga_upload_is_stored_as_a_raw_asset(): void
    {
        $this->assertProtobufSvgaUploadAccepted();
    }

    public function test_valid_zlib_protobuf_svga_upload_allows_default_empty_frame_messages(): void
    {
        $this->assertProtobufSvgaUploadAccepted(true);
    }

    private function assertProtobufSvgaUploadAccepted(bool $emptyFrame = false): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        [$path, $file] = $this->makeProtobufSvgaUpload($emptyFrame);
        $publicUrl = 'https://res.cloudinary.com/demo/raw/upload/gift.svga';

        $this->partialMock(CloudinaryUploadService::class, function ($mock) use ($publicUrl): void {
            $mock->shouldReceive('upload')
                ->once()
                ->withArgs(fn ($file, $type): bool => $file instanceof UploadedFile && $type === 'svga')
                ->andReturn([
                    'disk' => 'cloudinary',
                    'path' => $publicUrl,
                    'url' => $publicUrl,
                    'processed_url' => $publicUrl,
                    'processing_status' => 'completed',
                ]);
        });

        try {
            $this->postJson('/api/uploads', ['file' => $file])
                ->assertCreated()
                ->assertJsonPath('data.upload.type', 'svga')
                ->assertJsonPath('data.upload.url', $publicUrl);
        } finally {
            @unlink($path);
        }
    }

    public function test_svga_extension_does_not_allow_non_archive_content(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $path = tempnam(sys_get_temp_dir(), 'invalid-svga-');
        file_put_contents($path, 'not an SVGA archive');

        $this->partialMock(CloudinaryUploadService::class, function ($mock): void {
            $mock->shouldNotReceive('upload');
        });

        try {
            $this->postJson('/api/uploads', [
                'file' => new UploadedFile($path, 'gift.svga', 'application/octet-stream', UPLOAD_ERR_OK, true),
            ])->assertUnprocessable();
        } finally {
            @unlink($path);
        }

        $this->assertDatabaseCount('uploads', 0);
    }

    public function test_svga_upload_rejects_a_non_json_movie_spec(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        [$path, $file] = $this->makeSvgaUpload("\x0a\x03\x32\x2e\x30");

        $this->partialMock(CloudinaryUploadService::class, function ($mock): void {
            $mock->shouldNotReceive('upload');
        });

        try {
            $this->postJson('/api/uploads', ['file' => $file])->assertUnprocessable();
        } finally {
            @unlink($path);
        }

        $this->assertDatabaseCount('uploads', 0);
    }

    public function test_svga_upload_rejects_missing_or_invalid_image_assets(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        [$path, $file] = $this->makeSvgaUpload(null, false);

        $this->partialMock(CloudinaryUploadService::class, function ($mock): void {
            $mock->shouldNotReceive('upload');
        });

        try {
            $this->postJson('/api/uploads', ['file' => $file])->assertUnprocessable();
        } finally {
            @unlink($path);
        }

        $this->assertDatabaseCount('uploads', 0);
    }

    public function test_svga_upload_enforces_the_ten_megabyte_limit(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->partialMock(CloudinaryUploadService::class, function ($mock): void {
            $mock->shouldNotReceive('upload');
        });

        $this->postJson('/api/uploads', [
            'file' => UploadedFile::fake()->create('large.svga', 10241, 'application/octet-stream'),
        ])->assertUnprocessable();

        $this->assertDatabaseCount('uploads', 0);
    }

    public function test_svga_uses_raw_delivery_and_keeps_its_extension_in_the_public_id(): void
    {
        $service = new class extends CloudinaryUploadService
        {
            public function resolveResourceType(string $type): string
            {
                return $this->resourceTypeFor($type);
            }

            public function resolvePublicId(string $url, string $type): ?string
            {
                return $this->publicIdFor($url, $type);
            }

            public function resolveProcessedUrl(string $url, string $type): string
            {
                return $this->processedUrlFor($url, $type);
            }
        };
        $url = 'https://res.cloudinary.com/demo/raw/upload/v1780000000/deymake/uploads/animations/svga/user-7/gift.svga';

        $this->assertSame('raw', $service->resolveResourceType('svga'));
        $this->assertSame('deymake/uploads/animations/svga/user-7/gift.svga', $service->resolvePublicId($url, 'svga'));
        $this->assertSame($url, $service->resolveProcessedUrl($url, 'svga'));
    }

    private function makeSvgaUpload(?string $specContents = null, bool $includeImage = true): array
    {
        $path = tempnam(sys_get_temp_dir(), 'valid-svga-');
        $archive = new \ZipArchive();
        $this->assertTrue($archive->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        $spec = [
            'movie' => [
                'viewBox' => ['width' => 100, 'height' => 100],
                'fps' => 20,
                'frames' => 1,
            ],
            'sprites' => [[
                'imageKey' => 'gift',
                'frames' => [[
                    'alpha' => 1,
                    'layout' => ['x' => 0, 'y' => 0, 'width' => 100, 'height' => 100],
                ]],
            ]],
            'images' => ['gift' => 'images/gift'],
        ];
        $archive->addFromString('movie.spec', $specContents ?? json_encode($spec));
        if ($includeImage) {
            $archive->addFromString(
                'images/gift.png',
                base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/tmcAAAAASUVORK5CYII='),
            );
        }
        $archive->close();

        return [
            $path,
            new UploadedFile($path, 'gift.svga', 'application/octet-stream', UPLOAD_ERR_OK, true),
        ];
    }

    private function makeProtobufSvgaUpload(bool $emptyFrame = false): array
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/tmcAAAAASUVORK5CYII=');
        $layout = $this->protobufFloatField(1, 0)
            .$this->protobufFloatField(2, 0)
            .$this->protobufFloatField(3, 100)
            .$this->protobufFloatField(4, 100);
        $frame = $emptyFrame
            ? ''
            : $this->protobufFloatField(1, 1)
                .$this->protobufBytesField(2, $layout);
        $sprite = $this->protobufBytesField(1, 'gift')
            .$this->protobufBytesField(2, $frame);
        $parameters = $this->protobufFloatField(1, 100)
            .$this->protobufFloatField(2, 100)
            .$this->protobufVarintField(3, 20)
            .$this->protobufVarintField(4, 1);
        $image = $this->protobufBytesField(1, 'gift')
            .$this->protobufBytesField(2, $png);
        $movie = $this->protobufBytesField(1, '2.1.0')
            .$this->protobufBytesField(2, $parameters)
            .$this->protobufBytesField(3, $image)
            .$this->protobufBytesField(4, $sprite);

        $path = tempnam(sys_get_temp_dir(), 'protobuf-svga-');
        file_put_contents($path, gzcompress($movie));

        return [
            $path,
            new UploadedFile($path, 'gift.svga', 'application/zlib', UPLOAD_ERR_OK, true),
        ];
    }

    private function protobufBytesField(int $number, string $value): string
    {
        return $this->protobufVarint(($number << 3) | 2)
            .$this->protobufVarint(strlen($value))
            .$value;
    }

    private function protobufFloatField(int $number, float $value): string
    {
        return $this->protobufVarint(($number << 3) | 5).pack('g', $value);
    }

    private function protobufVarintField(int $number, int $value): string
    {
        return $this->protobufVarint($number << 3).$this->protobufVarint($value);
    }

    private function protobufVarint(int $value): string
    {
        $bytes = '';
        while ($value > 0x7f) {
            $bytes .= chr(($value & 0x7f) | 0x80);
            $value >>= 7;
        }

        return $bytes.chr($value);
    }
}
