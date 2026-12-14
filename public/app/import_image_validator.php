<?php
declare(strict_types=1);

const MUSEUM_IMPORT_IMAGE_MAX_BYTES = 20 * 1024 * 1024;
const MUSEUM_IMPORT_IMAGE_MAX_SIDE = 12000;
const MUSEUM_IMPORT_IMAGE_MAX_PIXELS = 100000000;
const MUSEUM_IMPORT_IMAGE_MAX_METADATA_BYTES = 2 * 1024 * 1024;
const MUSEUM_IMPORT_PNG_MAX_CHUNKS = 4096;
const MUSEUM_IMPORT_JPEG_MAX_MARKERS = 4096;
const MUSEUM_IMPORT_WEBP_MAX_CHUNKS = 1024;
const MUSEUM_IMPORT_IMAGE_DECODE_RESERVATION_BYTES = 256 * 1024 * 1024;

/** @return array{mime_type:string,width:int,height:int,size:int,sha256:string} */
function museum_import_validate_image_file(string $path): array
{
    if (!is_file($path) || is_link($path)) {
        throw new InvalidArgumentException('Import image must be a regular non-link file.');
    }
    $size = filesize($path);
    if (!is_int($size) || $size < 1 || $size > MUSEUM_IMPORT_IMAGE_MAX_BYTES) {
        throw new InvalidArgumentException('Import image exceeds the 20 MB limit or is empty.');
    }
    $bytes = file_get_contents($path);
    if (!is_string($bytes) || strlen($bytes) !== $size) {
        throw new RuntimeException('Import image could not be read completely.');
    }

    return museum_import_validate_image_bytes($bytes);
}

/** @return array{mime_type:string,width:int,height:int,size:int,sha256:string} */
function museum_import_validate_image_bytes(string $bytes): array
{
    $size = strlen($bytes);
    if ($size < 1 || $size > MUSEUM_IMPORT_IMAGE_MAX_BYTES) {
        throw new InvalidArgumentException('Import image exceeds the 20 MB limit or is empty.');
    }
    if (museum_import_embedded_raster_signature_count($bytes) > 8) {
        throw new InvalidArgumentException('Image exceeds the maximum raster nesting depth of eight.');
    }
    if (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
        [$width, $height] = museum_import_validate_png_bytes($bytes);
        $mimeType = 'image/png';
    } elseif (str_starts_with($bytes, "\xFF\xD8")) {
        [$width, $height] = museum_import_validate_jpeg_bytes($bytes);
        $mimeType = 'image/jpeg';
    } elseif (strlen($bytes) >= 12 && substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WEBP') {
        [$width, $height] = museum_import_validate_webp_bytes($bytes);
        $mimeType = 'image/webp';
    } elseif (strlen($bytes) >= 12 && substr($bytes, 4, 4) === 'ftyp') {
        throw new InvalidArgumentException('HEIC/HEIF images are not supported. Use JPEG, PNG, or WebP.');
    } else {
        throw new InvalidArgumentException('Unsupported image format. Use JPEG, PNG, or WebP.');
    }

    museum_import_decode_raster($bytes, $mimeType, $width, $height);

    return [
        'mime_type' => $mimeType,
        'width' => $width,
        'height' => $height,
        'size' => $size,
        'sha256' => hash('sha256', $bytes),
    ];
}

function museum_import_decode_raster(string $bytes, string $mimeType, int $width, int $height): void
{
    $reservation = strlen($bytes) + ($width * $height * 4) + (16 * 1024 * 1024);
    if ($reservation > MUSEUM_IMPORT_IMAGE_DECODE_RESERVATION_BYTES) {
        throw new InvalidArgumentException('Decoded image exceeds the 256 MiB parser reservation.');
    }
    $decoded = museum_import_run_decode_worker(museum_import_decode_worker_command(), $bytes, 2.0);
    if (($decoded['mime_type'] ?? '') !== $mimeType || (int)($decoded['width'] ?? 0) !== $width || (int)($decoded['height'] ?? 0) !== $height) {
        throw new InvalidArgumentException('Image payload could not be fully decoded.');
    }
}

/** @return list<string> */
function museum_import_decode_worker_command(): array
{
    $command = [PHP_BINARY, '-d', 'memory_limit=256M', '-d', 'max_execution_time=2'];
    if (DIRECTORY_SEPARATOR === '\\' && extension_loaded('gd')) {
        // Load GD exactly once; a host php.ini may already enable it and emit
        // a startup warning that corrupts the worker's JSON-only response.
        array_splice($command, 1, 0, ['-n']);
        $command[] = '-d';
        $command[] = 'extension_dir=' . (string)ini_get('extension_dir');
        $command[] = '-d';
        $command[] = 'extension=gd';
    }
    $command[] = __DIR__ . '/import_image_decode_worker.php';
    return $command;
}

/** @param list<string> $command @return array{mime_type:string,width:int,height:int} */
function museum_import_run_decode_worker(array $command, string $bytes, float $timeoutSeconds): array
{
    if ($timeoutSeconds <= 0 || $timeoutSeconds > 2.0 || !function_exists('proc_open')) {
        throw new RuntimeException('The isolated image decoder is unavailable.');
    }
    $environment = ['MUSEUM_IMPORT_WORKER' => '1'];
    foreach (DIRECTORY_SEPARATOR === '\\' ? ['SystemRoot', 'TEMP', 'TMP'] : ['TMPDIR'] as $name) {
        $value = getenv($name);
        if (is_string($value) && $value !== '' && !str_contains($value, "\0")) {
            $environment[$name] = $value;
        }
    }
    $workingDirectory = realpath(dirname(PHP_BINARY));
    if (!is_string($workingDirectory) || !is_dir($workingDirectory)) {
        throw new RuntimeException('The isolated image decoder working directory is unavailable.');
    }
    $input = @tmpfile();
    if (!is_resource($input)) {
        throw new RuntimeException('The isolated image decoder input could not be prepared.');
    }
    $inputLength = strlen($bytes);
    $inputOffset = 0;
    while ($inputOffset < $inputLength) {
        $written = @fwrite($input, substr($bytes, $inputOffset, min(65536, $inputLength - $inputOffset)));
        if (!is_int($written) || $written < 1) {
            fclose($input);
            throw new RuntimeException('The isolated image decoder input was incomplete.');
        }
        $inputOffset += $written;
    }
    if (!rewind($input)) {
        fclose($input);
        throw new RuntimeException('The isolated image decoder input could not be prepared.');
    }
    $pipes = [];
    $startedAt = microtime(true);
    $process = @proc_open(
        $command,
        [$input, ['pipe', 'w'], ['pipe', 'w']],
        $pipes,
        $workingDirectory,
        $environment,
        ['bypass_shell' => true]
    );
    if (!is_resource($process) || !isset($pipes[1], $pipes[2])) {
        fclose($input);
        throw new RuntimeException('The isolated image decoder could not start.');
    }
    $stdout = '';
    $stderr = '';
    $processClosed = false;
    try {
        foreach ($pipes as $pipe) {
            stream_set_blocking($pipe, false);
        }
        while (true) {
            if (microtime(true) - $startedAt >= $timeoutSeconds) {
                proc_terminate($process, 9);
                throw new RuntimeException('Image decode exceeded the enforced time limit.');
            }
            $status = proc_get_status($process);
            if (!$status['running']) break;
            usleep(10000);
        }
        $stdout .= stream_get_contents($pipes[1]) ?: '';
        $stderr .= stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        $reportedExitCode = (int) $status['exitcode'];
        $closedExitCode = proc_close($process);
        $processClosed = true;
        $exitCode = $reportedExitCode >= 0 ? $reportedExitCode : $closedExitCode;
        if ($exitCode !== 0) throw new InvalidArgumentException('Image payload could not be fully decoded.');
        $decoded = json_decode($stdout, true);
        if (!is_array($decoded)) throw new InvalidArgumentException('Image decoder returned an invalid result.');
        return ['mime_type'=>(string)($decoded['mime_type']??''),'width'=>(int)($decoded['width']??0),'height'=>(int)($decoded['height']??0)];
    } finally {
        foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
        if (is_resource($input)) fclose($input);
        if (!$processClosed && is_resource($process)) {
            $status = proc_get_status($process);
            if ($status['running']) {
                proc_terminate($process, 9);
                $terminationDeadline = microtime(true) + 0.5;
                do {
                    usleep(10000);
                    $status = proc_get_status($process);
                } while ($status['running'] && microtime(true) < $terminationDeadline);
            }
            if (!$status['running']) {
                proc_close($process);
            }
        }
    }
}

function museum_import_embedded_raster_signature_count(string $bytes): int
{
    return substr_count($bytes, "\x89PNG\r\n\x1a\n")
        + substr_count($bytes, "\xFF\xD8")
        + substr_count($bytes, 'RIFF');
}

/** @return array{0:int,1:int} */
function museum_import_validate_jpeg_bytes(string $bytes): array
{
    $length = strlen($bytes);
    $offset = 2;
    $markerCount = 1;
    $metadataBytes = 0;
    $frameCount = 0;
    $width = 0;
    $height = 0;
    $sawScan = false;
    $inEntropyData = false;
    $deadline = microtime(true) + 2.0;
    $frameMarkers = [0xC0 => true, 0xC1 => true, 0xC2 => true, 0xC3 => true, 0xC5 => true, 0xC6 => true, 0xC7 => true, 0xC9 => true, 0xCA => true, 0xCB => true, 0xCD => true, 0xCE => true, 0xCF => true];

    while ($offset < $length) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('JPEG validation exceeded the 2 second limit.');
        }
        if ($inEntropyData) {
            $next = strpos($bytes, "\xFF", $offset);
            if ($next === false) {
                throw new InvalidArgumentException('JPEG is missing its EOI marker.');
            }
            $offset = $next;
        }
        if ($bytes[$offset] !== "\xFF") {
            throw new InvalidArgumentException('JPEG marker framing is invalid.');
        }
        while ($offset < $length && $bytes[$offset] === "\xFF") $offset++;
        if ($offset >= $length) {
            throw new InvalidArgumentException('JPEG is missing its EOI marker.');
        }
        $marker = ord($bytes[$offset++]);
        if ($inEntropyData && $marker === 0x00) {
            $inEntropyData = true;
            continue;
        }
        if ($inEntropyData && $marker >= 0xD0 && $marker <= 0xD7) {
            if (++$markerCount > MUSEUM_IMPORT_JPEG_MAX_MARKERS) {
                throw new InvalidArgumentException('JPEG exceeds the 4,096 marker limit.');
            }
            continue;
        }
        $inEntropyData = false;
        if (++$markerCount > MUSEUM_IMPORT_JPEG_MAX_MARKERS) {
            throw new InvalidArgumentException('JPEG exceeds the 4,096 marker limit.');
        }
        if ($marker === 0xD9) {
            if ($offset !== $length) {
                throw new InvalidArgumentException('JPEG contains trailing bytes after EOI.');
            }
            if ($frameCount !== 1) {
                throw new InvalidArgumentException('JPEG must contain exactly one frame.');
            }
            if (!$sawScan) {
                throw new InvalidArgumentException('JPEG is missing scan data.');
            }
            return [$width, $height];
        }
        if ($marker === 0xD8 || $marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD7)) {
            throw new InvalidArgumentException('JPEG contains an unexpected standalone marker.');
        }
        if ($length - $offset < 2) {
            throw new InvalidArgumentException('JPEG segment is truncated.');
        }
        $segmentLength = unpack('nlength', substr($bytes, $offset, 2))['length'];
        if (!is_int($segmentLength) || $segmentLength < 2 || $segmentLength > $length - $offset) {
            throw new InvalidArgumentException('JPEG segment length is invalid.');
        }
        $payloadLength = $segmentLength - 2;
        $payload = substr($bytes, $offset + 2, $payloadLength);
        if (isset($frameMarkers[$marker])) {
            $frameCount++;
            if ($frameCount > 1) {
                throw new InvalidArgumentException('JPEG must contain exactly one frame.');
            }
            if ($payloadLength < 6) {
                throw new InvalidArgumentException('JPEG frame header is truncated.');
            }
            $dimensions = unpack('nheight/nwidth', substr($payload, 1, 4));
            $width = (int) $dimensions['width'];
            $height = (int) $dimensions['height'];
            museum_import_validate_image_dimensions($width, $height);
        } elseif (($marker >= 0xE0 && $marker <= 0xEF) || $marker === 0xFE) {
            $metadataBytes += $payloadLength;
            if ($metadataBytes > MUSEUM_IMPORT_IMAGE_MAX_METADATA_BYTES) {
                throw new InvalidArgumentException('JPEG metadata exceeds the 2 MB limit.');
            }
        } elseif ($marker === 0xDA) {
            if ($frameCount !== 1 || $payloadLength < 6) {
                throw new InvalidArgumentException('JPEG scan header is invalid or precedes its frame.');
            }
            $sawScan = true;
            $inEntropyData = true;
        }
        $offset += $segmentLength;
    }
    throw new InvalidArgumentException('JPEG is missing its EOI marker.');
}

/** @return array{0:int,1:int} */
function museum_import_validate_webp_bytes(string $bytes): array
{
    $length = strlen($bytes);
    $declaredSize = unpack('Vsize', substr($bytes, 4, 4))['size'];
    if (!is_int($declaredSize) || $declaredSize + 8 !== $length) {
        throw new InvalidArgumentException('WebP RIFF size does not match the file; trailing or truncated bytes are forbidden.');
    }
    $offset = 12;
    $chunkCount = 0;
    $metadataBytes = 0;
    $width = 0;
    $height = 0;
    $canvasWidth = 0;
    $canvasHeight = 0;
    $imageChunks = 0;
    $vp8xCount = 0;
    $deadline = microtime(true) + 2.0;

    while ($offset < $length) {
        if (++$chunkCount > MUSEUM_IMPORT_WEBP_MAX_CHUNKS) {
            throw new InvalidArgumentException('WebP exceeds the 1,024 chunk limit.');
        }
        if (microtime(true) > $deadline) {
            throw new RuntimeException('WebP validation exceeded the 2 second limit.');
        }
        if ($length - $offset < 8) {
            throw new InvalidArgumentException('WebP chunk header is truncated.');
        }
        $type = substr($bytes, $offset, 4);
        $chunkLength = unpack('Vlength', substr($bytes, $offset + 4, 4))['length'];
        if (!is_int($chunkLength)) {
            throw new InvalidArgumentException('WebP chunk length is invalid.');
        }
        $paddedLength = $chunkLength + ($chunkLength % 2);
        if ($paddedLength > $length - $offset - 8) {
            throw new InvalidArgumentException('WebP chunk exceeds the RIFF boundary.');
        }
        $data = substr($bytes, $offset + 8, $chunkLength);
        if ($type === 'VP8X') {
            if (++$vp8xCount > 1 || $chunkLength !== 10) {
                throw new InvalidArgumentException('WebP must contain at most one valid VP8X chunk.');
            }
            if ((ord($data[0]) & 0x02) !== 0) {
                throw new InvalidArgumentException('WebP animated content is not supported.');
            }
            $canvasWidth = museum_import_uint24le(substr($data, 4, 3)) + 1;
            $canvasHeight = museum_import_uint24le(substr($data, 7, 3)) + 1;
            museum_import_validate_image_dimensions($canvasWidth, $canvasHeight);
        } elseif ($type === 'ANIM' || $type === 'ANMF') {
            throw new InvalidArgumentException('WebP animated content is not supported.');
        } elseif ($type === 'EXIF' || $type === 'XMP ' || $type === 'ICCP') {
            $metadataBytes += $chunkLength;
            if ($metadataBytes > MUSEUM_IMPORT_IMAGE_MAX_METADATA_BYTES) {
                throw new InvalidArgumentException('WebP metadata exceeds the 2 MB limit.');
            }
        } elseif ($type === 'VP8 ') {
            if (++$imageChunks > 1 || $chunkLength < 10 || substr($data, 3, 3) !== "\x9D\x01\x2A") {
                throw new InvalidArgumentException('WebP VP8 image payload is invalid.');
            }
            $width = unpack('vwidth', substr($data, 6, 2))['width'] & 0x3FFF;
            $height = unpack('vheight', substr($data, 8, 2))['height'] & 0x3FFF;
            museum_import_validate_image_dimensions($width, $height);
        } elseif ($type === 'VP8L') {
            if (++$imageChunks > 1 || $chunkLength < 5 || ord($data[0]) !== 0x2F) {
                throw new InvalidArgumentException('WebP VP8L image payload is invalid.');
            }
            $bits = unpack('Vbits', substr($data, 1, 4))['bits'];
            $width = ($bits & 0x3FFF) + 1;
            $height = (($bits >> 14) & 0x3FFF) + 1;
            museum_import_validate_image_dimensions($width, $height);
        } elseif (!in_array($type, ['ALPH'], true)) {
            $metadataBytes += $chunkLength;
            if ($metadataBytes > MUSEUM_IMPORT_IMAGE_MAX_METADATA_BYTES) {
                throw new InvalidArgumentException('WebP metadata exceeds the 2 MB limit.');
            }
        }
        $offset += 8 + $paddedLength;
    }
    if ($offset !== $length || $imageChunks !== 1) {
        throw new InvalidArgumentException('WebP must contain exactly one complete image payload.');
    }
    if ($vp8xCount === 1 && ($width !== $canvasWidth || $height !== $canvasHeight)) {
        throw new InvalidArgumentException('WebP canvas dimensions do not match its image payload.');
    }
    return [$width, $height];
}

function museum_import_uint24le(string $bytes): int
{
    return ord($bytes[0]) | (ord($bytes[1]) << 8) | (ord($bytes[2]) << 16);
}

/** @return array{0:int,1:int} */
function museum_import_validate_png_bytes(string $bytes): array
{
    $length = strlen($bytes);
    $offset = 8;
    $chunkCount = 0;
    $metadataBytes = 0;
    $width = 0;
    $height = 0;
    $sawHeader = false;
    $sawImageData = false;
    $sawEnd = false;
    $deadline = microtime(true) + 2.0;
    $metadataChunks = ['tEXt' => true, 'zTXt' => true, 'iTXt' => true, 'iCCP' => true, 'eXIf' => true];
    $animationChunks = ['acTL' => true, 'fcTL' => true, 'fdAT' => true];

    while ($offset < $length) {
        if (++$chunkCount > MUSEUM_IMPORT_PNG_MAX_CHUNKS) {
            throw new InvalidArgumentException('PNG exceeds the 4,096 chunk limit.');
        }
        if (microtime(true) > $deadline) {
            throw new RuntimeException('PNG validation exceeded the 2 second limit.');
        }
        if ($length - $offset < 12) {
            throw new InvalidArgumentException('PNG is truncated or has trailing bytes.');
        }
        $chunkLength = unpack('Nlength', substr($bytes, $offset, 4))['length'];
        if (!is_int($chunkLength) || $chunkLength > $length - $offset - 12) {
            throw new InvalidArgumentException('PNG chunk length exceeds the remaining file.');
        }
        $type = substr($bytes, $offset + 4, 4);
        if (preg_match('/^[A-Za-z]{4}$/D', $type) !== 1) {
            throw new InvalidArgumentException('PNG contains an invalid chunk type.');
        }
        $data = substr($bytes, $offset + 8, $chunkLength);
        $storedCrc = substr($bytes, $offset + 8 + $chunkLength, 4);
        $calculatedCrc = pack('H*', hash('crc32b', $type . $data));
        if (!hash_equals($storedCrc, $calculatedCrc)) {
            throw new InvalidArgumentException('PNG chunk CRC is invalid.');
        }

        if (!$sawHeader && ($type !== 'IHDR' || $chunkLength !== 13)) {
            throw new InvalidArgumentException('PNG IHDR must be the first chunk.');
        }
        if ($type === 'IHDR') {
            if ($sawHeader || $chunkLength !== 13) {
                throw new InvalidArgumentException('PNG must contain exactly one valid IHDR chunk.');
            }
            $dimensions = unpack('Nwidth/Nheight', substr($data, 0, 8));
            $width = (int) $dimensions['width'];
            $height = (int) $dimensions['height'];
            museum_import_validate_image_dimensions($width, $height);
            $sawHeader = true;
        } elseif (isset($animationChunks[$type])) {
            throw new InvalidArgumentException('PNG animated content is not supported.');
        } elseif (isset($metadataChunks[$type]) || (ord($type[0]) & 0x20) !== 0) {
            $metadataBytes += $chunkLength;
            if ($metadataBytes > MUSEUM_IMPORT_IMAGE_MAX_METADATA_BYTES) {
                throw new InvalidArgumentException('PNG metadata exceeds the 2 MB limit.');
            }
        } elseif ($type === 'IDAT') {
            $sawImageData = true;
        } elseif ($type === 'IEND') {
            if ($sawEnd || $chunkLength !== 0) {
                throw new InvalidArgumentException('PNG must contain one empty IEND chunk.');
            }
            $sawEnd = true;
            $offset += 12;
            if ($offset !== $length) {
                throw new InvalidArgumentException('PNG contains trailing bytes after IEND.');
            }
            break;
        } elseif ((ord($type[0]) & 0x20) === 0) {
            throw new InvalidArgumentException('PNG contains an unsupported critical chunk.');
        }

        $offset += 12 + $chunkLength;
    }

    if (!$sawHeader || !$sawImageData || !$sawEnd) {
        throw new InvalidArgumentException('PNG is missing required structural chunks.');
    }
    return [$width, $height];
}

function museum_import_validate_image_dimensions(int $width, int $height): void
{
    if ($width < 1 || $height < 1) {
        throw new InvalidArgumentException('Image dimensions must be positive.');
    }
    if ($width > MUSEUM_IMPORT_IMAGE_MAX_SIDE || $height > MUSEUM_IMPORT_IMAGE_MAX_SIDE) {
        throw new InvalidArgumentException('Image dimensions exceed the 12,000 pixel side limit.');
    }
    if ($width * $height > MUSEUM_IMPORT_IMAGE_MAX_PIXELS) {
        throw new InvalidArgumentException('Image dimensions exceed the 100 megapixels limit.');
    }
}
