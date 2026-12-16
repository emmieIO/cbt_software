<?php

namespace App\Services;

use Illuminate\Support\Facades\File;
use RuntimeException;

class PlainTextDocumentExtractor implements DocumentTextExtractor
{
    public function supports(string $mimeType, string $extension): bool
    {
        return in_array(strtolower($extension), ['txt', 'md'], true)
            && in_array($mimeType, ['text/plain', 'text/markdown', 'text/x-markdown'], true);
    }

    public function extract(string $path): ExtractedDocumentText
    {
        $text = File::get($path);
        foreach (["\xFF\xFE\x00\x00" => 'UTF-32LE', "\x00\x00\xFE\xFF" => 'UTF-32BE', "\xFF\xFE" => 'UTF-16LE', "\xFE\xFF" => 'UTF-16BE'] as $bom => $encoding) {
            if (str_starts_with($text, $bom)) {
                $encoded = substr($text, strlen($bom));
                if (! mb_check_encoding($encoded, $encoding)) {
                    throw new RuntimeException('The text document contains invalid Unicode encoding. Export it as UTF-8 and retry.');
                }
                $text = mb_convert_encoding($encoded, 'UTF-8', $encoding);
                break;
            }
        }

        if (! mb_check_encoding($text, 'UTF-8') || str_contains($text, "\0")) {
            throw new RuntimeException('The text document must use UTF-8, or UTF-16/UTF-32 with a byte-order mark.');
        }
        if (trim(str_replace("\xEF\xBB\xBF", '', $text)) === '') {
            throw new RuntimeException('No readable text was found in this document.');
        }

        $pages = [];
        foreach (explode("\f", $text) as $index => $page) {
            if (trim($page) !== '') {
                $pages[] = ['number' => $index + 1, 'text' => $page];
            }
        }

        return new ExtractedDocumentText($text, $pages, 'plain_text', paginated: str_contains($text, "\f"));
    }
}
