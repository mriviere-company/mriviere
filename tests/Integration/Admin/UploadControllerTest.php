<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin;

use Symfony\Component\HttpFoundation\File\UploadedFile;

final class UploadControllerTest extends AdminWebTestCase
{
    /** @var list<string> */
    private array $cleanup = [];

    protected function tearDown(): void
    {
        foreach ($this->cleanup as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        parent::tearDown();
    }

    public function testUploadsAWebpAndReturnsItsPublicUrlAndSize(): void
    {
        $source = $this->tempImage('webp');
        $size = filesize($source);

        $this->client->request('POST', '/api/admin/upload', ['kind' => 'profile'], [
            'file' => new UploadedFile($source, 'Photo Profil.webp', 'image/webp', null, true),
        ]);

        self::assertResponseStatusCodeSame(201);
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertMatchesRegularExpression('#^/uploads/profile/photo-profil-[0-9a-f]{8}\.webp$#', $data['url']);
        self::assertSame('image/webp', $data['mime']);
        self::assertSame($size, $data['size']);

        $stored = static::getContainer()->getParameter('kernel.project_dir') . '/public' . $data['url'];
        $this->cleanup[] = $stored;
        self::assertFileExists($stored);
    }

    public function testRejectsAFileThatIsNotAnImage(): void
    {
        $source = tempnam(sys_get_temp_dir(), 'upload-test-');
        $this->cleanup[] = $source;
        file_put_contents($source, "pas une image\n");

        $this->client->request('POST', '/api/admin/upload', ['kind' => 'profile'], [
            'file' => new UploadedFile($source, 'notes.webp', 'image/webp', null, true),
        ]);

        self::assertResponseStatusCodeSame(415);
    }

    private function tempImage(string $format): string
    {
        $path = tempnam(sys_get_temp_dir(), 'upload-test-');
        $this->cleanup[] = $path;
        $image = imagecreatetruecolor(8, 10);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 15, 42, 95));
        $format === 'webp' ? imagewebp($image, $path) : imagepng($image, $path);

        return $path;
    }
}
