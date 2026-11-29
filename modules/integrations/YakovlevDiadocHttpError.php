<?php
declare(strict_types=1);

namespace Modules\Integrations;

final class YakovlevDiadocHttpError extends \RuntimeException
{
    public readonly ?string $providerCode;

    public function __construct(int $status,?string $providerCode)
    {
        parent::__construct('DIADOC_LOCAL_HTTP_'.$status,$status);
        $this->providerCode = $providerCode!==null && preg_match('/\ADiadocApi\.[A-Za-z0-9.]{1,80}\z/D',$providerCode)
            ? $providerCode : null;
    }
}
