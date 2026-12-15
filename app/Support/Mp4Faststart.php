<?php

namespace App\Support;

use Throwable;

/**
 * Moves an MP4/MOV file's index (its "moov" box) in front of the video data, in place, so a browser
 * can start playing it while it downloads. Phones and editors often write the index at the end, and
 * then the browser has to fetch the whole file (or seek to its end) before showing the first frame.
 *
 * Same result as ffmpeg's "-movflags +faststart", in plain PHP: only the order of the boxes and the
 * chunk offsets inside the index change; the audio and video data is copied byte for byte.
 */
final class Mp4Faststart
{
    // Boxes on the way from the index down to the chunk offset tables (stco / co64)
    private const CONTAINERS = ['trak', 'mdia', 'minf', 'stbl'];

    /**
     * True when the file was rewritten. False when it already starts with its index, or is not a
     * file this can handle (then it is left untouched).
     */
    public static function apply(string $path): bool
    {
        $temp = null;

        try {
            $fileSize = filesize($path);
            $boxes = $fileSize ? self::topLevelBoxes($path, $fileSize) : null;
            if ($boxes === null) {
                return false;
            }

            $types = array_column($boxes, 'type');
            if (in_array('moof', $types, true) || count(array_keys($types, 'moov', true)) !== 1) {
                return false; // fragmented (already streams) or not a normal MP4
            }

            $moov = $boxes[array_search('moov', $types, true)];
            $mdatIndex = array_search('mdat', $types, true);
            if ($mdatIndex === false || $moov['offset'] < $boxes[$mdatIndex]['offset']) {
                return false;
            }

            // Moving the index in front of the data pushes the data between them back by the index size
            $dataStart = $boxes[$mdatIndex]['offset'];
            $moovEnd = $moov['offset'] + $moov['size'];
            $shift = static fn (int $offset): int => $offset >= $dataStart && $offset < $moov['offset'] ? $offset + $moov['size'] : $offset;

            $index = file_get_contents($path, false, null, $moov['offset'], $moov['size']);
            if ($index === false || strlen($index) !== $moov['size'] || ! self::shiftChunkOffsets($index, $moov['header'], $moov['size'], $shift)) {
                return false;
            }

            $temp = $path.'.faststart.tmp';
            $in = fopen($path, 'rb');
            $out = fopen($temp, 'wb');
            $copied = stream_copy_to_stream($in, $out, $dataStart, 0)
                + fwrite($out, $index)
                + stream_copy_to_stream($in, $out, $moov['offset'] - $dataStart, $dataStart)
                + stream_copy_to_stream($in, $out, $fileSize - $moovEnd, $moovEnd);
            fclose($in);
            fclose($out);

            if ($copied !== $fileSize || filesize($temp) !== $fileSize || ! rename($temp, $path)) {
                return false;
            }
            $temp = null;

            return true;
        } catch (Throwable $exception) {
            report($exception);

            return false;
        } finally {
            if ($temp !== null && is_file($temp)) {
                @unlink($temp);
            }
        }
    }

    /** @return array<int, array{type: string, offset: int, size: int, header: int}>|null */
    private static function topLevelBoxes(string $path, int $fileSize): ?array
    {
        $handle = fopen($path, 'rb');
        $boxes = [];
        $offset = 0;

        try {
            while ($offset < $fileSize) {
                fseek($handle, $offset);
                $box = self::readHeader((string) fread($handle, 16), 0, $fileSize - $offset);
                if ($box === null) {
                    return null;
                }

                $boxes[] = ['offset' => $offset] + $box;
                $offset += $box['size'];
            }
        } finally {
            fclose($handle);
        }

        return $boxes;
    }

    /**
     * Type, size and header length of the box starting at $at, or null when it is not a valid box
     * (sizes are 32-bit, or 64-bit when the 32-bit size is 1; 0 means "up to the end").
     *
     * @return array{type: string, size: int, header: int}|null
     */
    private static function readHeader(string $bytes, int $at, int $room): ?array
    {
        if (strlen($bytes) < $at + 8) {
            return null;
        }

        $size = unpack('N', $bytes, $at)[1];
        $type = substr($bytes, $at + 4, 4);
        $header = 8;

        if ($size === 1) {
            if (strlen($bytes) < $at + 16) {
                return null;
            }
            $size = unpack('J', $bytes, $at + 8)[1];
            $header = 16;
        } elseif ($size === 0) {
            $size = $room;
        }

        if ($size < $header || $size > $room || ! preg_match('/^[\x20-\x7E]{4}$/', $type)) {
            return null;
        }

        return ['type' => $type, 'size' => $size, 'header' => $header];
    }

    /**
     * Applies $shift to every chunk offset in the boxes between $start and $end of $bytes, descending
     * into the containers that lead to them. False when the index can't be handled (compressed index,
     * damaged boxes, or an offset that no longer fits in 32 bits).
     */
    private static function shiftChunkOffsets(string &$bytes, int $start, int $end, \Closure $shift): bool
    {
        for ($at = $start; $at < $end;) {
            $box = self::readHeader($bytes, $at, $end - $at);
            if ($box === null) {
                return false;
            }

            $body = $at + $box['header'];
            $boxEnd = $at + $box['size'];

            if ($box['type'] === 'cmov') {
                return false;
            }

            if (in_array($box['type'], self::CONTAINERS, true)
                && ! self::shiftChunkOffsets($bytes, $body, $boxEnd, $shift)) {
                return false;
            }

            if ($box['type'] === 'stco' || $box['type'] === 'co64') {
                $width = $box['type'] === 'stco' ? 4 : 8;
                $count = $boxEnd - $body >= 8 ? unpack('N', $bytes, $body + 4)[1] : -1;
                if ($count < 0 || $body + 8 + $count * $width > $boxEnd) {
                    return false;
                }

                $format = $width === 4 ? 'N' : 'J';
                $table = '';
                for ($i = 0, $entry = $body + 8; $i < $count; $i++, $entry += $width) {
                    $offset = $shift(unpack($format, $bytes, $entry)[1]);
                    if ($width === 4 && $offset > 0xFFFFFFFF) {
                        return false;
                    }
                    $table .= pack($format, $offset);
                }
                $bytes = substr_replace($bytes, $table, $body + 8, $count * $width);
            }

            $at = $boxEnd;
        }

        return true;
    }
}
