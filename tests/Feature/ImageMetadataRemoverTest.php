<?php

use App\Services\ImageMetadataRemover;
use App\Support\Images\UnreadableImage;

/*
 * The images in tests/Fixtures/images were written by Pillow, with extra blocks added by
 * hand. All metadata in them that is text starts with SECRET. The photos also hold a
 * position (GPS), an orientation and a colour profile. photo.jpg has a second photo and a
 * piece of video behind it, as some phones store it.
 */

/** What is left of the image after cleaning. */
function cleaned(string $image): string
{
    $path = tempnam(sys_get_temp_dir(), 'atelier-test');
    file_put_contents($path, $image);

    try {
        app(ImageMetadataRemover::class)->remove($path);

        return file_get_contents($path);
    } finally {
        unlink($path);
    }
}

/** @return list<int> */
function pixels(string $image): array
{
    $decoded = imagecreatefromstring($image);
    $pixels = [];

    for ($y = 0; $y < imagesy($decoded); $y++) {
        for ($x = 0; $x < imagesx($decoded); $x++) {
            $pixels[] = imagecolorat($decoded, $x, $y);
        }
    }

    return $pixels;
}

/** An EXIF block that holds an orientation and nothing else. */
function orientationOnly(int $orientation): string
{
    return "MM\0\x2A\0\0\0\x08"."\0\x01"."\x01\x12\0\x03\0\0\0\x01\0".chr($orientation)."\0\0"."\0\0\0\0";
}

function pngChunk(string $type, string $data): string
{
    return pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
}

it('leaves no metadata in an image', function (string $name) {
    $original = imageFixture($name);
    $clean = cleaned($original);

    expect($original)->toContain('SECRET')
        ->and($clean)->not->toContain('SECRET')
        ->and($clean)->not->toContain('xmpmeta')
        ->and(strlen($clean))->toBeLessThan(strlen($original));
})->with(['photo.jpg', 'photo.png', 'photo.webp', 'animated.gif', 'animated.png', 'animated.webp']);

// GD cannot read an animated WebP; its frames are compared below.
it('does not change a pixel', function (string $name) {
    expect(pixels(cleaned(imageFixture($name))))->toBe(pixels(imageFixture($name)));
})->with(['photo.jpg', 'photo.png', 'photo.webp', 'animated.gif', 'animated.png']);

it('keeps the orientation, and only that, of the EXIF data', function (string $name, string $block) {
    $clean = cleaned(imageFixture($name));

    expect($clean)->toContain($block)
        ->and(substr_count($clean, "MM\0\x2A"))->toBe(1)
        ->and($clean)->not->toContain("II\x2A\0");
})->with([
    ['photo.jpg', "\xFF\xE1\0\x22Exif\0\0".orientationOnly(6)],
    ['photo.png', pngChunk('eXIf', orientationOnly(3))],
    ['photo.webp', "EXIF\x1A\0\0\0".orientationOnly(8)],
]);

it('leaves out the EXIF block of an image that is upright', function () {
    $clean = cleaned(imageFixture('animated.webp'));

    // The flags of the file header no longer announce EXIF (8) or XMP (4).
    expect($clean)->not->toContain('EXIF')
        ->and(ord($clean[20]) & 0x0C)->toBe(0);
});

it('keeps the colour profile', function (string $name, string $header) {
    $original = imageFixture($name);
    $start = strpos($original, $header);

    expect($start)->not->toBeFalse()
        ->and(cleaned($original))->toContain(substr($original, $start, 300));
})->with([
    ['photo.jpg', 'ICC_PROFILE'],
    ['photo.png', 'iCCP'],
    ['photo.webp', 'ICCP'],
]);

it('keeps only the main picture of a JPEG', function () {
    $original = imageFixture('photo.jpg');
    $clean = cleaned($original);

    expect(substr_count($original, "\xFF\xD8\xFF"))->toBe(2)
        ->and(substr_count($clean, "\xFF\xD8\xFF"))->toBe(1)
        ->and(substr($clean, -2))->toBe("\xFF\xD9");
});

it('takes the preview image out of the JFIF header', function () {
    $original = cleaned(imageFixture('photo.jpg'));
    $withPreview = "\xFF\xD8\xFF\xE0\0\x13JFIF\0\x01\x01\0\0\x01\0\x01\x01\x01abc"
        ."\xFF\xE0\0\x0BJFXX\0\x13abc".substr($original, 20);

    expect(cleaned($withPreview))->toBe($original);
});

it('takes nothing but the metadata out of an animated GIF', function () {
    $original = imageFixture('animated.gif');
    $comment = "\x21\xFE\x0ESECRET-COMMENT\0";
    $xmpStart = strpos($original, "\x21\xFF\x0BXMP DataXMP");
    $xmpEnd = strpos($original, "\x02\x01\0\0", $xmpStart) + 4;

    $expected = str_replace(
        [substr($original, $xmpStart, $xmpEnd - $xmpStart), $comment, 'SECRET-TRAILER'], '', $original,
    );

    expect(cleaned($original))->toBe($expected)
        ->and($expected)->toContain('NETSCAPE2.0')
        ->and(substr_count($expected, "\x21\xF9\x04"))->toBe(3);
});

it('keeps every frame of an animated WebP and PNG', function (string $name, array $blocks) {
    $original = imageFixture($name);
    $clean = cleaned($original);

    foreach ($blocks as $type => $count) {
        expect(substr_count($original, $type))->toBe($count);
        $offset = 0;

        for ($i = 0; $i < $count; $i++) {
            $offset = strpos($original, $type, $offset);
            $length = $name === 'animated.png'
                ? unpack('N', $original, $offset - 4)[1]
                : unpack('V', $original, $offset + 4)[1];

            expect($clean)->toContain(substr($original, $offset, $length + 8));
            $offset++;
        }
    }
})->with([
    ['animated.webp', ['ANIM' => 1, 'ANMF' => 3]],
    ['animated.png', ['acTL' => 1, 'fcTL' => 2, 'fdAT' => 1]],
]);

it('writes a WebP whose size field is right', function (string $name) {
    $clean = cleaned(imageFixture($name));

    expect(unpack('V', $clean, 4)[1])->toBe(strlen($clean) - 8);
})->with(['photo.webp', 'animated.webp']);

it('finds nothing left to remove in a cleaned image', function (string $name) {
    $remover = app(ImageMetadataRemover::class);
    $path = tempnam(sys_get_temp_dir(), 'atelier-test');
    file_put_contents($path, $original = imageFixture($name));

    expect($remover->hasMetadata($path))->toBeTrue()
        ->and(file_get_contents($path))->toBe($original)
        ->and($remover->remove($path))->toBeTrue();

    $clean = file_get_contents($path);

    expect($remover->hasMetadata($path))->toBeFalse()
        ->and($remover->remove($path))->toBeFalse()
        ->and(file_get_contents($path))->toBe($clean);

    unlink($path);
})->with(['photo.jpg', 'photo.png', 'photo.webp', 'animated.gif', 'animated.png', 'animated.webp']);

it('drops what is not part of the picture from inside a WebP frame', function () {
    $original = cleaned(imageFixture('animated.webp'));
    $frame = strpos($original, 'ANMF');
    $size = unpack('V', $original, $frame + 4)[1];
    $extra = 'note'.pack('V', 6).'SECRET';
    $withNote = substr($original, 0, $frame + 4).pack('V', $size + strlen($extra))
        .substr($original, $frame + 8, $size).$extra.substr($original, $frame + 8 + $size);
    $withNote = substr_replace($withNote, pack('V', strlen($withNote) - 8), 4, 4);

    expect(cleaned($withNote))->toBe($original);
});

it('drops reserved segments from a JPEG', function () {
    $original = cleaned(imageFixture('photo.jpg'));

    expect(cleaned("\xFF\xD8\xFF\xC8\0\x08SECRET".substr($original, 2)))->toBe($original);
});

it('keeps the colour profile of a GIF', function () {
    $original = cleaned(imageFixture('animated.gif'));
    $profile = "\x21\xFF\x0BICCRGBG1012\x03abc\0";
    $withProfile = substr($original, 0, -1).$profile.';';

    expect(cleaned($withProfile))->toBe($withProfile);
});

it('accepts a GIF without its end byte, or with a 0 in front of it', function () {
    $original = cleaned(imageFixture('animated.gif'));
    $withoutEnd = substr($original, 0, -1);

    expect(cleaned($withoutEnd))->toBe($original)
        ->and(cleaned($withoutEnd."\0;"))->toBe($original);
});

it('does not read a large image into memory', function () {
    $image = cleaned(imageFixture('photo.jpg'));
    $path = tempnam(sys_get_temp_dir(), 'atelier-test');
    file_put_contents($path, substr($image, 0, -2));

    // 32 MB more of picture data, and metadata behind it.
    for ($i = 0; $i < 32; $i++) {
        file_put_contents($path, str_repeat("\x11", 1 << 20), FILE_APPEND);
    }

    file_put_contents($path, "\xFF\xD9SECRET", FILE_APPEND);
    memory_reset_peak_usage();
    $memory = memory_get_usage();

    expect(app(ImageMetadataRemover::class)->remove($path))->toBeTrue()
        ->and(memory_get_peak_usage() - $memory)->toBeLessThan(2 << 20);
    unlink($path);
});

it('works in a folder that is reached through a symbolic link', function () {
    $folder = sys_get_temp_dir().'/atelier-test-'.uniqid();
    mkdir($folder);
    symlink($folder, "{$folder}-link");
    file_put_contents("{$folder}/photo.jpg", imageFixture('photo.jpg'));

    app(ImageMetadataRemover::class)->remove("{$folder}-link/photo.jpg");

    expect(file_get_contents("{$folder}/photo.jpg"))->not->toContain('SECRET')
        ->and(array_values(array_diff(scandir($folder), ['.', '..'])))->toBe(['photo.jpg']);
    unlink("{$folder}/photo.jpg");
    unlink("{$folder}-link");
    rmdir($folder);
});

it('refuses a damaged image and leaves the file as it is', function (string $image) {
    $path = tempnam(sys_get_temp_dir(), 'atelier-test');
    file_put_contents($path, $image);

    expect(fn () => app(ImageMetadataRemover::class)->remove($path))->toThrow(UnreadableImage::class)
        ->and(file_get_contents($path))->toBe($image);

    unlink($path);
})->with([
    'JPEG cut in its metadata' => fn () => substr(imageFixture('photo.jpg'), 0, 300),
    'JPEG cut in its picture' => fn () => substr(cleaned(imageFixture('photo.jpg')), 0, -40),
    'JPEG without a picture' => "\xFF\xD8\xFF\xD9",
    'PNG cut off' => fn () => substr(imageFixture('photo.png'), 0, 900),
    'PNG without a picture' => "\x89PNG\r\n\x1A\n".pngChunk('IEND', ''),
    'WebP cut off' => fn () => substr(imageFixture('photo.webp'), 0, 700),
    'WebP without a picture' => "RIFF\x04\0\0\0WEBP",
    'GIF cut off' => fn () => substr(imageFixture('animated.gif'), 0, 2000),
    'GIF without a picture' => fn () => substr(imageFixture('animated.gif'), 0, 13).';',
    'GIF of an unknown version' => fn () => 'GIF88a'.substr(imageFixture('animated.gif'), 6),
]);

it('does not touch a file of another type', function (string $content) {
    expect(cleaned($content))->toBe($content);
})->with([
    'PDF' => "%PDF-1.7\n/Author (SECRET)",
    'BMP' => "BM\x3A\0\0\0SECRET",
    'empty file' => '',
]);

it('keeps the permissions of the file', function () {
    $path = tempnam(sys_get_temp_dir(), 'atelier-test');
    file_put_contents($path, imageFixture('photo.png'));
    chmod($path, 0640);

    app(ImageMetadataRemover::class)->remove($path);
    clearstatcache();

    expect(fileperms($path) & 0777)->toBe(0640);
    unlink($path);
});
