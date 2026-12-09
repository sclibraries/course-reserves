<?php

namespace app\services;

/** Validates syllabus input and resolves its contents before a staff submission looks up its target. */
class SyllabusPayloadPreparer
{
    private $uploadValidator;
    private $fetchGoogleDocText;

    public function __construct(SyllabusUploadValidator $uploadValidator, callable $fetchGoogleDocText)
    {
        $this->uploadValidator = $uploadValidator;
        $this->fetchGoogleDocText = $fetchGoogleDocText;
    }

    public function prepare(array $payload)
    {
        if (array_key_exists('google_doc_url', $payload)) {
            return $this->prepareGoogleDoc($payload);
        }
        $upload = $this->uploadValidator->validate($payload);
        return [
            'source' => 'upload',
            'document_id' => null,
            'source_url' => null,
            'original_filename' => $upload['original_filename'],
            'mime_type' => $upload['mime_type'],
            'bytes' => $upload['bytes'],
            'text' => $upload['extracted_text'],
            'extension' => $upload['mime_type'] === SyllabusUploadValidator::PDF_MIME ? 'pdf' : 'docx',
        ];
    }

    private function prepareGoogleDoc(array $payload)
    {
        if (array_intersect(['filename', 'mime_type', 'content_base64', 'extracted_text'], array_keys($payload))) {
            throw new SyllabusException('Send a Google Doc link or a file, not both.', 'invalid_syllabus', 400);
        }
        $documentId = GoogleDocUrl::documentId($payload['google_doc_url']);
        if ($documentId === null) {
            throw new SyllabusException(
                'Use a Google Docs link in the form https://docs.google.com/document/d/ID/…',
                'invalid_google_doc_url',
                422
            );
        }
        $text = call_user_func($this->fetchGoogleDocText, $documentId);
        return [
            'source' => 'google_doc',
            'document_id' => $documentId,
            'source_url' => GoogleDocUrl::sourceUrl($documentId),
            'original_filename' => 'syllabus.txt',
            'mime_type' => 'text/plain',
            'bytes' => $text,
            'text' => $text,
            'extension' => 'txt',
        ];
    }
}
