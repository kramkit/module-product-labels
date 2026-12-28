<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Model;

use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Filesystem;

class Assets
{
    private const MAX_BYTES = 2 * 1024 * 1024;
    private const MAX_PIXELS = 2048 * 2048;
    private const MAX_DIMENSION = 2048;

    public function __construct(private readonly Http $request, private readonly Filesystem $filesystem)
    {
    }

    public function upload(string $field): string
    {
        $file = $this->request->getFiles($field);
        if (!is_array($file) || ($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null)
            || !is_uploaded_file($file['tmp_name'])) {
            throw new LocalizedException(__('Choose a PNG, JPEG or WebP file to upload.'));
        }
        $source = $file['tmp_name'];
        $data = file_get_contents($source, false, null, 0, self::MAX_BYTES + 1);
        if ($data === false || strlen($data) > self::MAX_BYTES || $data === '') {
            throw new LocalizedException(__('Images must be 2 MB or smaller.'));
        }

        $size = @getimagesizefromstring($data);
        $format = match ($size[2] ?? null) {
            IMAGETYPE_PNG => 'png',
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_WEBP => 'webp',
            default => '',
        };
        if ($format === '' || !is_array($size)) {
            throw new LocalizedException(__('Upload a valid PNG, JPEG or WebP image.'));
        }
        if ($size[0] < 1 || $size[1] < 1 || $size[0] > self::MAX_DIMENSION || $size[1] > self::MAX_DIMENSION
            || $size[0] * $size[1] > self::MAX_PIXELS) {
            throw new LocalizedException(__('Images must be at most 2048 × 2048 pixels.'));
        }

        $image = @imagecreatefromstring($data);
        if ($image === false) {
            throw new LocalizedException(__('The image could not be decoded.'));
        }

        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new LocalizedException(__('The image could not be processed.'));
        }
        try {
            imagesavealpha($image, true);
            $encoded = match ($format) {
                'png' => imagepng($image, $stream, 6),
                'jpg' => imagejpeg($image, $stream, 90),
                'webp' => function_exists('imagewebp') && imagewebp($image, $stream, 88),
            };
            rewind($stream);
            $clean = $encoded ? stream_get_contents($stream) : false;
        } finally {
            fclose($stream);
        }
        if ($clean === false || $clean === '' || strlen($clean) > self::MAX_BYTES) {
            throw new LocalizedException(__('Re-export the image at a smaller size or use another supported format.'));
        }

        $path = 'kramkit/productlabels/' . bin2hex(random_bytes(16)) . '.' . $format;
        $this->filesystem->getDirectoryWrite(DirectoryList::MEDIA)->writeFile($path, $clean);
        return $path;
    }
}
