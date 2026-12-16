<?php

namespace App\Services;

use App\Models\KnowledgeDocument;
use RuntimeException;

class DocumentTextExtractionService
{
    public function __construct(
        private readonly PdfTextExtractor $pdfTextExtractor,
        private readonly KnowledgeTextNormalizer $knowledgeTextNormalizer,
        private readonly PlainTextDocumentExtractor $plainTextDocumentExtractor,
        private readonly OfficeDocumentTextExtractor $officeDocumentTextExtractor,
    ) {}

    public function extract(KnowledgeDocument $document, string $path): ExtractedDocumentText
    {
        $extractors = [$this->pdfTextExtractor, $this->plainTextDocumentExtractor, $this->officeDocumentTextExtractor];
        $originalExtension = strtolower(pathinfo($document->original_name, PATHINFO_EXTENSION));
        $extension = in_array($originalExtension, ['pdf', 'txt', 'md', ...OfficeDocumentTextExtractor::EXTENSIONS], true)
            ? $originalExtension : $document->extension;

        foreach ($extractors as $extractor) {
            if ($extractor->supports($document->mime_type, $extension)) {
                $extracted = $extractor instanceof OfficeDocumentTextExtractor
                    ? $extractor->extract($path, $extension) : $extractor->extract($path);

                return $this->knowledgeTextNormalizer->normalize($extracted);
            }
        }

        throw new RuntimeException(
            'Text extraction is not yet supported for '.$document->extension.' documents.'
        );
    }

    /** @return array<int, string> */
    public function supportedUploadExtensions(): array
    {
        return ['pdf', 'txt', 'md', ...($this->officeDocumentTextExtractor->binary() !== null ? OfficeDocumentTextExtractor::EXTENSIONS : [])];
    }
}
