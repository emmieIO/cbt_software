<?php

namespace App\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Throwable;
use ZipArchive;

class OfficeDocumentTextExtractor implements DocumentTextExtractor
{
    public const EXTENSIONS = ['doc', 'docx', 'rtf', 'odt'];

    public function __construct(private readonly PdfTextExtractor $pdfTextExtractor) {}

    public function binary(): ?string
    {
        $configured = config('knowledge.documents.office_binary');
        if (is_string($configured) && $configured !== '') {
            return is_file($configured) && is_executable($configured) ? $configured : null;
        }

        $finder = new ExecutableFinder;

        return $finder->find('libreoffice') ?? $finder->find('soffice', extraDirs: ['/Applications/LibreOffice.app/Contents/MacOS']);
    }

    public function supports(string $mimeType, string $extension): bool
    {
        return in_array(strtolower($extension), self::EXTENSIONS, true);
    }

    public function extract(string $path, ?string $extension = null): ExtractedDocumentText
    {
        $binary = $this->binary();
        if ($binary === null) {
            throw new RuntimeException('Word, RTF and ODT processing is unavailable on this server. LibreOffice Writer must be configured before retrying.');
        }
        $extension = strtolower($extension ?? pathinfo($path, PATHINFO_EXTENSION));
        if (! in_array($extension, self::EXTENSIONS, true)) {
            throw new RuntimeException('This Office document format is not supported.');
        }
        if (in_array($extension, ['docx', 'odt'], true)) {
            $this->verifyArchive($path, $extension);
        }

        $directory = storage_path('app/private/tmp/knowledge-office/'.Str::uuid());
        File::ensureDirectoryExists($directory.'/profile/user', 0700);

        try {
            File::copy($path, $directory.'/source.'.$extension);
            File::put($directory.'/profile/user/registrymodifications.xcu', <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<oor:items xmlns:oor="http://openoffice.org/2001/registry">
    <item oor:path="/org.openoffice.Office.Common/Security/Scripting">
        <prop oor:name="DisableMacrosExecution" oor:op="fuse"><value>true</value></prop>
        <prop oor:name="DisableActiveContent" oor:op="fuse"><value>true</value></prop>
        <prop oor:name="BlockUntrustedRefererLinks" oor:op="fuse"><value>true</value></prop>
    </item>
</oor:items>
XML);
            $profile = 'file://'.implode('/', array_map('rawurlencode', explode('/', $directory.'/profile')));

            try {
                $result = Process::timeout((int) config('knowledge.documents.office_timeout', 120))
                    ->run([
                        $binary, '-env:UserInstallation='.$profile, '--headless', '--nologo', '--nodefault',
                        '--norestore', '--nofirststartwizard', '--convert-to', 'pdf:writer_pdf_Export',
                        '--outdir', $directory, $directory.'/source.'.$extension,
                    ]);
            } catch (Throwable $exception) {
                throw new RuntimeException('The Office document converter could not finish. Check the converter configuration or split the document and retry.', previous: $exception);
            }

            $pdf = $directory.'/source.pdf';
            if ($result->failed() || ! File::isFile($pdf) || File::size($pdf) === 0) {
                throw new RuntimeException('The Office document could not be converted. Check that it is a valid, unencrypted Word, RTF or ODT file.');
            }
            if (File::size($pdf) > (int) config('knowledge.documents.max_converted_bytes', 52_428_800)) {
                throw new RuntimeException('The converted document is too large to process. Split it into smaller documents and retry.');
            }

            $extracted = $this->pdfTextExtractor->extract($pdf);

            return new ExtractedDocumentText($extracted->text, $extracted->pages, 'office_'.$extracted->method);
        } finally {
            File::deleteDirectory($directory);
        }
    }

    private function verifyArchive(string $path, string $extension): void
    {
        $archive = new ZipArchive;
        if ($archive->open($path, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('The Office document is not a valid, unencrypted DOCX or ODT file.');
        }

        try {
            $bytes = 0;
            for ($index = 0; $index < $archive->numFiles; $index++) {
                $entry = $archive->statIndex($index);
                if ($entry === false || ($entry['encryption_method'] ?? ZipArchive::EM_NONE) !== ZipArchive::EM_NONE) {
                    throw new RuntimeException('Encrypted Office documents cannot be processed.');
                }
                $bytes += $entry['size'];
                if ($archive->numFiles > 10_000 || $bytes > (int) config('knowledge.documents.max_uncompressed_bytes', 104_857_600)) {
                    throw new RuntimeException('The Office document contains too much expanded content. Split it into smaller documents and retry.');
                }
            }
            $member = $extension === 'docx' ? 'word/document.xml' : 'content.xml';
            if ($archive->locateName($member) === false) {
                throw new RuntimeException('The Office document is missing its main text content.');
            }
        } finally {
            $archive->close();
        }
    }
}
