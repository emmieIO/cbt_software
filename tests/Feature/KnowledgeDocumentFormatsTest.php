<?php

use App\Jobs\ProcessKnowledgeDocumentJob;
use App\Models\KnowledgeDocument;
use App\Models\User;
use App\Services\DocumentTextExtractionService;
use App\Services\ExtractedDocumentText;
use App\Services\KnowledgeTextNormalizer;
use App\Services\OfficeDocumentTextExtractor;
use App\Services\PdfTextExtractor;
use App\Services\PlainTextDocumentExtractor;
use App\Services\TextChunkingService;
use Illuminate\Http\UploadedFile;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Storage::fake('local');
    Queue::fake();
    Http::preventStrayRequests();
    config(['knowledge.documents.office_binary' => '/definitely-missing/libreoffice']);
    $this->actor = User::factory()->create(['permissions' => [User::PERMISSION_MANAGE_KNOWLEDGE_BASE]]);
    $this->actingAs($this->actor);
    $this->directory = storage_path('framework/testing/knowledge-formats-'.Str::uuid());
    File::ensureDirectoryExists($this->directory, 0700);
});

afterEach(function () {
    File::deleteDirectory($this->directory);
});

test('the upload page advertises only formats the server can process', function (bool $officeAvailable) {
    config(['knowledge.documents.office_binary' => $officeAvailable ? PHP_BINARY : '/definitely-missing/libreoffice']);
    $expected = ['pdf', 'txt', 'md', ...($officeAvailable ? OfficeDocumentTextExtractor::EXTENSIONS : [])];
    expect(app(DocumentTextExtractionService::class)->supportedUploadExtensions())->toBe($expected);
    $this->get(route('knowledge-documents.index'))->assertInertia(fn (Assert $page) => $page->where('supportedUploadExtensions', $expected));
})->with([true, false]);

test('text and markdown upload and process into normalized private chunks without fabricated pages', function (string $extension) {
    $text = "QUADRATIC EQUATIONS\n\nFactorise x² + 5x + 6 = 0.\n\nWorked Example 1\n\n(x + 2)(x + 3) = 0. &#x20; The roots are −2 and −3.";
    $file = UploadedFile::fake()->createWithContent('lesson.'.$extension, $text);
    $this->post(route('knowledge-documents.store'), ['title' => 'Algebra note', 'document_type' => 'lesson_note', 'file' => $file])
        ->assertSessionHasNoErrors();
    $document = KnowledgeDocument::query()->sole();
    $checksum = $document->checksum;
    $job = new ProcessKnowledgeDocumentJob($document->id);
    $job->handle(app(DocumentTextExtractionService::class), app(TextChunkingService::class));
    $job->handle(app(DocumentTextExtractionService::class), app(TextChunkingService::class));
    $chunk = $document->chunks()->sole();
    expect($document->refresh()->processing_status)->toBe('completed')
        ->and($document->approval_status)->toBe('pending')
        ->and($document->extension)->toBe($extension)
        ->and($document->path)->toEndWith('.'.$extension)
        ->and($document->checksum)->toBe($checksum)
        ->and($document->metadata['extraction_method'])->toBe('plain_text')
        ->and($chunk->content)->toContain('x² + 5x + 6 = 0', '−2 and −3')->not->toContain('&#x20;')
        ->and($chunk->metadata)->not->toHaveKey('page_start')->not->toHaveKey('page_end')
        ->and(Storage::disk('local')->get($document->path))->toBe($text)
        ->and($chunk->content_hash)->toBe(hash('sha256', $chunk->content));
    Http::assertNothingSent();
})->with(['txt', 'md']);

test('text extraction preserves explicit page breaks and common Unicode encodings', function (string $encoding, string $bom) {
    $text = "FIRST LESSON\n\nA quadratic has x² as its highest power.\fSECOND LESSON\n\nThe roots satisfy x² = 4.";
    $path = $this->directory.'/lesson.txt';
    File::put($path, $bom.mb_convert_encoding($text, $encoding, 'UTF-8'));
    $extracted = app(KnowledgeTextNormalizer::class)->normalize(app(PlainTextDocumentExtractor::class)->extract($path));
    $chunks = app(TextChunkingService::class)->chunk($extracted);
    expect($extracted->paginated)->toBeTrue()
        ->and(array_column($extracted->pages, 'number'))->toBe([1, 2])
        ->and($extracted->text)->toContain('x²', '--- Page 2 ---')
        ->and($chunks[0]['metadata'])->toBe(['page_start' => 1, 'page_end' => 2]);
})->with([
    'UTF-8' => ['UTF-8', "\xEF\xBB\xBF"],
    'UTF-16LE' => ['UTF-16LE', "\xFF\xFE"],
    'UTF-16BE' => ['UTF-16BE', "\xFE\xFF"],
    'UTF-32LE' => ['UTF-32LE', "\xFF\xFE\x00\x00"],
    'UTF-32BE' => ['UTF-32BE', "\x00\x00\xFE\xFF"],
]);

test('empty or binary content cannot be treated as readable text', function (string $content, string $message) {
    $path = $this->directory.'/lesson.txt';
    File::put($path, $content);
    expect(fn () => app(PlainTextDocumentExtractor::class)->extract($path))->toThrow(RuntimeException::class, $message);
})->with([
    'empty' => ['  ', 'No readable text'],
    'BOM only' => ["\xEF\xBB\xBF", 'No readable text'],
    'binary' => ["word\x00document", 'must use UTF-8'],
    'invalid UTF-8' => ["\xFF\xF0invalid", 'must use UTF-8'],
    'truncated UTF-16' => ["\xFF\xFE\x78", 'invalid Unicode encoding'],
]);

test('unavailable or disguised formats fail before files and jobs are created', function (string $name, string $mime) {
    $this->post(route('knowledge-documents.store'), ['title' => 'Unsupported note', 'document_type' => 'lesson_note',
        'file' => UploadedFile::fake()->create($name, 10, $mime)])->assertSessionHasErrors('file');
    expect(KnowledgeDocument::query()->count())->toBe(0)->and(Storage::disk('local')->allFiles())->toBe([]);
    Queue::assertNothingPushed();
})->with([
    'Word without converter' => ['lesson.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
    'legacy Word without converter' => ['lesson.doc', 'application/msword'],
    'RTF without converter' => ['lesson.rtf', 'application/rtf'],
    'ODT without converter' => ['lesson.odt', 'application/vnd.oasis.opendocument.text'],
    'renamed PDF' => ['lesson.docx', 'application/pdf'],
    'executable suffix' => ['lesson.exe', 'text/plain'],
    'HTML renamed text' => ['lesson.txt', 'text/html'],
]);

test('office uploads preserve extensions and process through the existing PDF extractor', function (string $extension, string $mime) {
    config(['knowledge.documents.office_binary' => PHP_BINARY]);
    $file = UploadedFile::fake()->create('lesson.'.$extension, 2, $mime);
    $this->post(route('knowledge-documents.store'), ['title' => 'Office note', 'document_type' => 'lesson_note', 'file' => $file])
        ->assertSessionHasNoErrors();
    $document = KnowledgeDocument::query()->sole();
    if (in_array($extension, ['docx', 'odt'], true)) {
        $path = Storage::disk('local')->path($document->path);
        formatArchive($path, $extension);
        $document->update(['checksum' => hash_file('sha256', $path)]);
    }
    $original = Storage::disk('local')->get($document->path);
    $directory = null;
    Process::fake(function (PendingProcess $process) use (&$directory, $extension) {
        $directory = dirname($process->command[array_key_last($process->command)]);
        expect($process->command)->toContain('--headless', 'pdf:writer_pdf_Export', $directory.'/source.'.$extension)
            ->and($process->timeout)->toBe(120)
            ->and(File::get($directory.'/profile/user/registrymodifications.xcu'))->toContain('DisableMacrosExecution', 'DisableActiveContent', '<value>true</value>');
        File::put($directory.'/source.pdf', '%PDF-1.7 converted lesson');

        return Process::result();
    });
    $this->partialMock(PdfTextExtractor::class)->shouldReceive('extract')->once()->andReturn(new ExtractedDocumentText(
        'Quadratic expressions include x².', [['number' => 2, 'text' => 'Quadratic expressions include x².']], 'pdf_text',
    ));
    (new ProcessKnowledgeDocumentJob($document->id))->handle(app(DocumentTextExtractionService::class), app(TextChunkingService::class));
    expect($document->refresh()->processing_status)->toBe('completed')
        ->and($document->extension)->toBe($extension)
        ->and($document->metadata['extraction_method'])->toBe('office_pdf_text')
        ->and($document->chunks()->sole()->content)->toContain('x²')
        ->and($document->chunks()->sole()->metadata)->toBe(['page_start' => 2, 'page_end' => 2])
        ->and(Storage::disk('local')->get($document->path))->toBe($original)
        ->and(File::exists($directory))->toBeFalse();
    Http::assertNothingSent();
})->with([
    'Word DOC' => ['doc', 'application/msword'],
    'Word DOCX' => ['docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
    'RTF' => ['rtf', 'application/rtf'],
    'ODT' => ['odt', 'application/vnd.oasis.opendocument.text'],
]);

test('office conversion failures are sanitized and temporary copies are cleaned', function (string $failure) {
    config(['knowledge.documents.office_binary' => PHP_BINARY]);
    $path = $this->directory.'/lesson.rtf';
    File::put($path, '{\\rtf1\\ansi Lesson note.}');
    $directory = null;
    Process::fake(function (PendingProcess $process) use (&$directory, $failure) {
        $directory = dirname($process->command[array_key_last($process->command)]);
        if ($failure === 'exception') {
            throw new RuntimeException('secret command /private/path/password');
        }
        if ($failure === 'oversized') {
            config(['knowledge.documents.max_converted_bytes' => 2]);
            File::put($directory.'/source.pdf', '%PDF-1.7 too large');
        }

        return Process::result(errorOutput: 'secret conversion details', exitCode: $failure === 'exit code' ? 1 : 0);
    });
    try {
        app(OfficeDocumentTextExtractor::class)->extract($path);
        test()->fail('Conversion should have failed.');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->not->toContain('secret', '/private/path');
    }
    expect(File::exists($directory))->toBeFalse()->and(File::get($path))->toBe('{\\rtf1\\ansi Lesson note.}');
})->with(['exception', 'exit code', 'no output', 'oversized']);

test('malformed or oversized archives are rejected before starting LibreOffice', function (bool $oversized) {
    config(['knowledge.documents.office_binary' => PHP_BINARY]);
    $path = $this->directory.'/lesson.docx';
    if ($oversized) {
        formatArchive($path, 'docx');
        config(['knowledge.documents.max_uncompressed_bytes' => 5]);
    } else {
        File::put($path, 'Not a Word document.');
    }
    Process::fake();
    expect(fn () => app(OfficeDocumentTextExtractor::class)->extract($path))->toThrow(RuntimeException::class);
    Process::assertNothingRan();
})->with([true, false]);

test('legacy stored Markdown and Office extension guesses still use the right extractor', function () {
    $path = $this->directory.'/old.txt';
    File::put($path, "# Algebra lesson\n\nFactorisation expresses x² as a product.");
    $document = KnowledgeDocument::factory()->make(['original_name' => 'lesson.md', 'extension' => 'txt', 'mime_type' => 'text/plain']);
    $extracted = app(DocumentTextExtractionService::class)->extract($document, $path);
    expect($extracted->text)->toContain('x²')->and($extracted->paginated)->toBeFalse();
    $office = KnowledgeDocument::factory()->make(['original_name' => 'lesson.docx', 'extension' => 'zip', 'mime_type' => 'application/zip']);
    expect(fn () => app(DocumentTextExtractionService::class)->extract($office, $path))
        ->toThrow(RuntimeException::class, 'LibreOffice Writer must be configured');
});

test('stored non-PDF documents record a clear failure when their converter is absent', function () {
    $path = 'knowledge-documents/legacy.doc';
    Storage::disk('local')->put($path, 'previously stored document');
    $document = KnowledgeDocument::factory()->create(['path' => $path, 'disk' => 'local', 'original_name' => 'legacy.doc',
        'extension' => 'doc', 'mime_type' => 'application/msword', 'checksum' => hash('sha256', 'previously stored document')]);
    expect(fn () => (new ProcessKnowledgeDocumentJob($document->id))->handle(app(DocumentTextExtractionService::class), app(TextChunkingService::class)))
        ->toThrow(RuntimeException::class, 'LibreOffice Writer must be configured');
    expect($document->refresh()->processing_status)->toBe('failed')
        ->and($document->processing_error)->toContain('LibreOffice Writer must be configured')
        ->and($document->chunks()->count())->toBe(0);
    Storage::disk('local')->assertExists($path);
});

test('real Word RTF and ODT files upload and become chunks using LibreOffice and Poppler', function () {
    config(['knowledge.documents.office_binary' => null]);
    $binary = app(OfficeDocumentTextExtractor::class)->binary();
    if ($binary === null) {
        test()->markTestSkipped('LibreOffice Writer is not installed in this test environment.');
    }
    config(['knowledge.documents.office_binary' => $binary]);
    $rtf = $this->directory.'/lesson.rtf';
    File::put($rtf, '{\\rtf1\\ansi\\deff0 Quadratic equations include x\\u178? + 5x + 6 = 0.\\par Worked Example: factorise into (x + 2)(x + 3).}');
    formatArchive($this->directory.'/lesson.docx', 'docx');
    formatArchive($this->directory.'/lesson.odt', 'odt');
    $result = Process::timeout(60)->run([
        $binary, '-env:UserInstallation=file://'.$this->directory.'/fixture-profile', '--headless', '--convert-to', 'doc:MS Word 97',
        '--outdir', $this->directory, $rtf,
    ]);
    expect($result->successful())->toBeTrue()->and(File::isFile($this->directory.'/lesson.doc'))->toBeTrue();

    foreach (OfficeDocumentTextExtractor::EXTENSIONS as $extension) {
        $path = $this->directory.'/lesson.'.$extension;
        $original = File::get($path);
        $file = new UploadedFile($path, 'lesson.'.$extension, null, null, true);
        $this->post(route('knowledge-documents.store'), ['title' => 'Real '.$extension.' note', 'document_type' => 'lesson_note', 'file' => $file])
            ->assertSessionHasNoErrors();
        $document = KnowledgeDocument::query()->where('original_name', 'lesson.'.$extension)->sole();
        $job = new ProcessKnowledgeDocumentJob($document->id);
        $job->handle(app(DocumentTextExtractionService::class), app(TextChunkingService::class));
        expect($document->refresh()->processing_status)->toBe('completed')
            ->and($document->metadata['extraction_method'])->toBe('office_pdf_text')
            ->and($document->chunks()->sole()->content)->toContain('Quadratic equations', 'x²', 'Worked Example', '(x + 2)(x + 3)')
            ->and($document->chunks()->sole()->metadata)->toBe(['page_start' => 1, 'page_end' => 1])
            ->and(Storage::disk('local')->get($document->path))->toBe($original);
    }
    Http::assertNothingSent();
})->group('office-integration');

function formatArchive(string $path, string $extension): void
{
    $archive = new ZipArchive;
    $archive->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    if ($extension === 'docx') {
        $archive->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
        $archive->addFromString('_rels/.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
        $archive->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>Quadratic equations include x² + 5x + 6 = 0.</w:t></w:r></w:p><w:p><w:r><w:t>Worked Example: factorise into (x + 2)(x + 3).</w:t></w:r></w:p></w:body></w:document>');
    } else {
        $archive->addFromString('mimetype', 'application/vnd.oasis.opendocument.text');
        $archive->setCompressionName('mimetype', ZipArchive::CM_STORE);
        $archive->addFromString('META-INF/manifest.xml', '<?xml version="1.0"?><manifest:manifest xmlns:manifest="urn:oasis:names:tc:opendocument:xmlns:manifest:1.0" manifest:version="1.2"><manifest:file-entry manifest:full-path="/" manifest:media-type="application/vnd.oasis.opendocument.text"/><manifest:file-entry manifest:full-path="content.xml" manifest:media-type="text/xml"/></manifest:manifest>');
        $archive->addFromString('content.xml', '<?xml version="1.0" encoding="UTF-8"?><office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0" office:version="1.2"><office:body><office:text><text:p>Quadratic equations include x² + 5x + 6 = 0.</text:p><text:p>Worked Example: factorise into (x + 2)(x + 3).</text:p></office:text></office:body></office:document-content>');
    }
    $archive->close();
}
