<?php

namespace BookStack\Uploads;

use BookStack\Exceptions\FileUploadException;
use BookStack\Exceptions\NotFoundException;
use Exception;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class AttachmentService
{
    public function __construct(
        protected FileStorage $storage,
    ) {
    }

    /**
     * Get an attachment by ID, ensuring it is visible to the current user.
     *
     * @throws NotFoundException
     */
    public function getVisibleAttachmentOrFail(string $id): Attachment
    {
        try {
            return Attachment::visible()->findOrFail(intval($id));
        } catch (ModelNotFoundException) {
            throw new NotFoundException(trans('errors.attachment_not_found'));
        }
    }

    /**
     * Stream an attachment from storage.
     *
     * @return resource|null
     */
    public function streamAttachmentFromStorage(Attachment $attachment)
    {
        return $this->storage->getReadStream($attachment->path);
    }

    /**
     * Read the file size of an attachment from storage, in bytes.
     */
    public function getAttachmentFileSize(Attachment $attachment): int
    {
        return $this->storage->getSize($attachment->path);
    }

    /**
     * Store a new attachment upon user upload.
     *
     * @throws FileUploadException
     */
    public function saveNewUpload(UploadedFile $uploadedFile, int $pageId): Attachment
    {
        $attachmentName = $uploadedFile->getClientOriginalName();
        $attachmentPath = $this->putFileInStorage($uploadedFile);
        $largestExistingOrder = Attachment::query()->where('uploaded_to', '=', $pageId)->max('order');

        /** @var Attachment $attachment */
        $attachment = Attachment::query()->forceCreate([
            'name'        => $attachmentName,
            'path'        => $attachmentPath,
            'extension'   => $uploadedFile->getClientOriginalExtension(),
            'uploaded_to' => $pageId,
            'created_by'  => user()->id,
            'updated_by'  => user()->id,
            'order'       => $largestExistingOrder + 1,
        ]);

        return $attachment;
    }

    /**
     * Store an upload, saving to a file and deleting any existing uploads
     * attached to that file.
     *
     * @throws FileUploadException
     */
    public function saveUpdatedUpload(UploadedFile $uploadedFile, Attachment $attachment): Attachment
    {
        if (!$attachment->external) {
            $this->deleteFileInStorage($attachment);
        }

        $attachmentName = $uploadedFile->getClientOriginalName();
        $attachmentPath = $this->putFileInStorage($uploadedFile);

        $attachment->name = $attachmentName;
        $attachment->path = $attachmentPath;
        $attachment->external = false;
        $attachment->extension = $uploadedFile->getClientOriginalExtension();
        $attachment->save();

        return $attachment;
    }

    /**
     * Сохраняет новое вложение или новую версию существующего вложения.
     *
     * (Если на странице уже есть вложение с таким именем,
     * создаёт следующую версию. Если нет — создаёт первую версию.)
     *
     * @throws FileUploadException
     */

    public function saveUploadWithVersion(UploadedFile $uploadedFile, int $pageId): Attachment
    {
        $attachmentName = $uploadedFile->getClientOriginalName();

        // Ищем последнюю версию вложения с таким именем на текущей странице.
        $existingAttachment = Attachment::query()
            ->where('uploaded_to', '=', $pageId)
            ->where('name', '=', $attachmentName)
            ->orderBy('version', 'desc')
            ->first();

        // Если вложения ещё нет, начинаем с первой версии.
        if ($existingAttachment === null) {
            $nextVersion = 1;
        } else {
            $nextVersion = $existingAttachment->version + 1;
        }

        // Сохраняем физический файл в хранилище.
        $attachmentPath = $this->putFileInStorage($uploadedFile);

        // Получаем максимальный порядок вложений на текущей странице.
        $largestExistingOrder = Attachment::query()
            ->where('uploaded_to', '=', $pageId)
            ->max('order');
       
        // Если вложение уже существует, сохраняем его положение в списке.
        // Если это первое вложение с таким именем, назначаем новый порядок.
        if ($existingAttachment === null) {
            $largestExistingOrder = Attachment::query()
                ->where('uploaded_to', '=', $pageId)
                ->max('order');

            if ($largestExistingOrder === null) {
                $nextOrder = 0;
            } else {
                $nextOrder = $largestExistingOrder + 1;
            }
        } else {
            $nextOrder = $existingAttachment->order;
        }

        /** @var Attachment $attachment */
        $attachment = Attachment::query()->forceCreate([
            'name'        => $attachmentName,
            'path'        => $attachmentPath,
            'extension'   => $uploadedFile->getClientOriginalExtension(),
            'uploaded_to' => $pageId,
            'created_by'  => user()->id,
            'updated_by'  => user()->id,
            'order'       => $nextOrder,
            'version'     => $nextVersion,
        ]);

        return $attachment;
    }

    /**
     * Группирует вложения по оригинальному имени и версии файла.
     *
     * @param \Illuminate\Database\Eloquent\Collection $attachments
     * @return \Illuminate\Support\Collection
     */
    public function groupAttachmentsByName($attachments)
    {
        $groupedAttachments = $attachments->groupBy('name');

        foreach ($groupedAttachments as $name => $attachmentVersions) {
            $groupedAttachments[$name] = $attachmentVersions
                ->sortBy('version')
                ->values();
        }

        return $groupedAttachments;
    }
    
    /**
     * Save a new File attachment from a given link and name.
     */
    public function saveNewFromLink(string $name, string $link, int $page_id): Attachment
    {
        $largestExistingOrder = Attachment::where('uploaded_to', '=', $page_id)->max('order');

        return Attachment::forceCreate([
            'name'        => $name,
            'path'        => $link,
            'external'    => true,
            'extension'   => '',
            'uploaded_to' => $page_id,
            'created_by'  => user()->id,
            'updated_by'  => user()->id,
            'order'       => $largestExistingOrder + 1,
        ]);
    }

    /**
     * Updates the ordering for a listing of attached files.
     */
    public function updateFileOrderWithinPage(array $attachmentOrder, int $pageId)
    {
        foreach ($attachmentOrder as $index => $attachmentId) {
            Attachment::query()->where('uploaded_to', '=', $pageId)
                ->where('id', '=', $attachmentId)
                ->update(['order' => $index]);
        }
    }

    /**
     * Update the details of a file.
     */

    public function updateFile(Attachment $attachment, array $requestData): Attachment
    {
        // Запоминаем исходное имя вложения.
        $originalAttachmentName = $attachment->name;

        // Проверяем, изменилось ли имя.
        $nameChanged = false;

        if (isset($requestData['name'])) {
            if ($originalAttachmentName !== $requestData['name']) {
                $nameChanged = true;
            }
        }

        // Если имя изменилось, присваиваем новое.
        if ($nameChanged) {
            $attachment->name = $requestData['name'];
        }

        // Обрабатываем внешнюю ссылку.
        $link = trim($requestData['link'] ?? '');

        if (!empty($link)) {
            if (!$attachment->external) {
                $this->deleteFileInStorage($attachment);
                $attachment->external = true;
                $attachment->extension = '';
            }

            $attachment->path = $link;
        }

        // Версионируем только при изменении имени.
        if ($nameChanged) {

            // Ищем вложения с новым именем на этой же странице.
            $existingAttachment = Attachment::query()
                ->where('uploaded_to', '=', $attachment->uploaded_to)
                ->where('name', '=', $attachment->name)
                ->where('id', '!=', $attachment->id)
                ->orderBy('version', 'desc')
                ->first();

            // Если целевая группа существует.
            if ($existingAttachment !== null) {
                $attachment->version = $existingAttachment->version + 1;
                $attachment->order = $existingAttachment->order;
            } else {
                // Если целевой группы нет, создаём новую.
                $attachment->version = 1;

                $largestExistingOrder = Attachment::query()
                    ->where('uploaded_to', '=', $attachment->uploaded_to)
                    ->max('order');

                if ($largestExistingOrder === null) {
                    $attachment->order = 0;
                } else {
                    $attachment->order = $largestExistingOrder + 1;
                }
            }
        }

        // Сохраняем изменения.
        $attachment->save();

        return $attachment->refresh();
    }

    /**
     * Delete a File from the database and storage.
     *
     * @throws Exception
     */
    public function deleteFile(Attachment $attachment)
    {
        if (!$attachment->external) {
            $this->deleteFileInStorage($attachment);
        }

        $attachment->delete();
    }

    /**
     * Delete a file from the filesystem it sits on.
     * Cleans any empty leftover folders.
     */
    public function deleteFileInStorage(Attachment $attachment): void
    {
        $this->storage->delete($attachment->path);
    }

    /**
     * Store a file in storage with the given filename.
     *
     * @throws FileUploadException
     */
    protected function putFileInStorage(UploadedFile $uploadedFile): string
    {
        $basePath = 'uploads/files/' . date('Y-m-M') . '/';

        return $this->storage->uploadFile(
            $uploadedFile,
            $basePath,
            $uploadedFile->getClientOriginalExtension(),
            ''
        );
    }

    /**
     * Get the file validation rules for attachments.
     */
    public static function getFileValidationRules(): array
    {
        return ['file', 'max:' . (config('app.upload_limit') * 1000)];
    }
}
