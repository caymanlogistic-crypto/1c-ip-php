<?php
declare(strict_types=1);

namespace Modules\Rental;

use App\Audit;
use PDO;
use RuntimeException;

final class InventoryPhoto
{
    private function __construct(
        private readonly string $source,
        private readonly string $extension,
        private readonly string $mime,
        private readonly string $filename,
        private readonly string $sha256,
    ) {}

    public static function fromUpload(mixed $upload): ?self
    {
        if ($upload===null || (is_array($upload) && ($upload['error']??null)===UPLOAD_ERR_NO_FILE)) return null;
        if (!is_array($upload) || ($upload['error']??null)!==UPLOAD_ERR_OK
            || !is_string($upload['tmp_name']??null) || !is_uploaded_file($upload['tmp_name'])
            || !is_int($upload['size']??null) || $upload['size']<1 || $upload['size']>5*1024*1024
            || !is_string($upload['name']??null)) {
            throw new RuntimeException('Выберите фото в PNG или JPEG размером до 5 МБ.',422);
        }
        $source=$upload['tmp_name'];
        $image=@getimagesize($source);
        $mime=$image['mime']??'';
        $extension=match($mime) {
            'image/png'=>'png',
            'image/jpeg'=>'jpg',
            default=>throw new RuntimeException('Фото должно быть в PNG или JPEG.',422),
        };
        $name=basename(str_replace('\\','/',$upload['name']));
        $filename=(mb_substr(pathinfo($name,PATHINFO_FILENAME),0,240) ?: 'Фото').'.'.$extension;
        $sha256=hash_file('sha256',$source);
        if ($sha256===false) throw new RuntimeException('Не удалось прочитать фото.',422);
        return new self($source,$extension,$mime,$filename,$sha256);
    }

    public function fingerprint(): array
    {
        return ['filename'=>$this->filename,'sha256'=>$this->sha256];
    }

    public function alreadyAttached(array $item): bool
    {
        return in_array($this->sha256,array_column($item['photos'],'sha256'),true);
    }

    public function store(PDO $db,int $objectId,int $objectVersion,array &$createdFiles): array
    {
        FileOrder::lock($db);
        $id=bin2hex(random_bytes(16));
        $path=Documents::directory().'/'.$id.'.'.$this->extension;
        $createdFiles[$id]=$path;
        if (!move_uploaded_file($this->source,$path)) throw new RuntimeException('Фото не сохранено.');
        $kind=PremisesInventory::PHOTO;
        $db->prepare("INSERT INTO rental_files(id,entity_type,entity_id,version,kind,filename,path,sha256,mime)
            VALUES(?,'object',?,?,?,?,?,?,?)")
            ->execute([$id,$objectId,$objectVersion,$kind,$this->filename,basename($path),$this->sha256,$this->mime]);
        FileOrder::assign($db,$id);
        Audit::record('document.upload','object',$objectId,null,['file'=>$id,'kind'=>$kind,'sha256'=>$this->sha256]);
        return ['id'=>$id,'sha256'=>$this->sha256];
    }
}
