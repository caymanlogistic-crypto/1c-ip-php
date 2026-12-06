<?php
declare(strict_types=1);

namespace Modules\Rental;

use App\{Audit, DB, View};
use PDO;
use RuntimeException;

final class AddendumReviewWord
{
    public const ACTIONS=['document.create','document.edit'];
    public const KIND='addendum-review-word';

    private function __construct(
        private string $path,
        private string $filename,
        private string $extension,
        private string $sha256,
    ) {}

    public static function fromUpload(mixed $file): ?self
    {
        if ($file===null || ($file['error'] ?? null)===UPLOAD_ERR_NO_FILE) return null;
        if (($file['error'] ?? null)!==UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null)
            || !is_string($file['name'] ?? null) || ($file['size'] ?? 0)<1 || $file['size']>20*1024*1024
            || !is_uploaded_file($file['tmp_name'])) {
            throw new RuntimeException('Выберите файл Word размером до 20 МБ.',422);
        }
        $name=basename(str_replace('\\','/',$file['name']));
        $extension=strtolower(pathinfo($name,PATHINFO_EXTENSION));
        if (!in_array($extension,['doc','docx'],true)) throw new RuntimeException('Выберите файл DOC или DOCX.',422);
        $filename=mb_substr(pathinfo($name,PATHINFO_FILENAME),0,245).'.'.$extension;
        $path=$file['tmp_name'];
        Documents::validateFile($path,$extension);
        $sha256=hash_file('sha256',$path);
        if ($sha256===false) throw new RuntimeException('Не удалось прочитать файл Word.',422);
        return new self($path,$filename,$extension,$sha256);
    }

    public function fingerprint(): array
    {
        return [$this->filename,$this->sha256];
    }

    public function save(PDO $db,int $id,int $version,array &$createdFiles): void
    {
        $fileId=bin2hex(random_bytes(16));
        $path=Documents::directory().'/'.$fileId.'.'.$this->extension;
        if (!move_uploaded_file($this->path,$path)) throw new RuntimeException('Файл Word не сохранён.');
        $createdFiles[$fileId]=$path;
        $mime=$this->extension==='docx'?DocxTemplate::MIME:'application/msword';
        $db->prepare("INSERT INTO rental_files(id,entity_type,entity_id,version,kind,filename,path,sha256,mime)
            VALUES(?,'document',?,?,?,?,?,?,?)")
            ->execute([$fileId,$id,$version,self::KIND,$this->filename,basename($path),$this->sha256,$mime]);
        FileOrder::assign($db,$fileId);
        Audit::record('document.upload','document',$id,null,['file'=>$fileId,'kind'=>self::KIND,'sha256'=>$this->sha256]);
    }

    public static function presentation(array $document): string
    {
        $q=DB::pdo()->prepare("SELECT id,version,filename FROM rental_files
            WHERE entity_type='document' AND entity_id=? AND kind=? ORDER BY upload_order DESC,id DESC LIMIT 1");
        $q->execute([$document['id'],self::KIND]);
        $file=$q->fetch();
        if (!$file) return '';
        return '<div class="registry-ui-modal-text"><strong>Последняя приложенная редакция Word</strong> · '
            .Controller::link('/rental/download?id='.$file['id'],$file['filename'])
            .' <span class="registry-ui-secondary">Версия ДС '.View::e($file['version']).'</span></div>';
    }

    public static function fields(?array $document): string
    {
        return RentalUI::reviewSection('Редакция Word для согласования',
            ($document?self::presentation($document):'')
            .'<label class="file-dropzone registry-ui-review-upload" data-file-dropzone>'
            .'<span class="dz-title">Приложите отредактированный Word</span>'
            .'<span class="btn btn-secondary">Выбрать файл</span>'
            .'<span class="dz-note">Необязательно. DOC или DOCX, до 20 МБ.</span>'
            .'<span class="registry-ui-modal-text" data-file-dropzone-selection aria-live="polite"></span>'
            .'<input type="file" name="addendum_review_word" accept=".doc,.docx" aria-label="Приложить отредактированный Word">'
            .'</label>');
    }
}
