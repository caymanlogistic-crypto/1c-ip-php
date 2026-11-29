<?php
declare(strict_types=1);

namespace Modules\Integrations;

final class YakovlevDiadocHttpError extends \RuntimeException
{
    public readonly ?string $providerCode;
    public readonly ?string $providerDetail;

    public function __construct(int $status,?string $providerCode,?string $detail=null)
    {
        parent::__construct('DIADOC_LOCAL_HTTP_'.$status,$status);
        $this->providerCode = $providerCode!==null && preg_match('/\ADiadocApi\.[A-Za-z0-9.]{1,80}\z/D',$providerCode)
            ? $providerCode : null;
        $this->providerDetail = self::safeDetail($detail);
    }

    private static function safeDetail(?string $detail): ?string
    {
        if ($detail===null || strlen($detail)>8192 || !mb_check_encoding($detail,'UTF-8')
            || preg_match('/[<>]|authorization|bearer|password|(?:refresh|access)[_ -]?token|client[_ -]?secret|api[_ -]?key|cookie/i',$detail)) {
            return null;
        }
        $line = trim(preg_replace('/[\x00-\x20\x7f]+/',' ',$detail));
        if ($line==='' || preg_match('/[A-Za-z0-9+=\/_-]{56,}/',$line)) return null;
        return mb_strimwidth($line,0,500,'…','UTF-8');
    }
}
