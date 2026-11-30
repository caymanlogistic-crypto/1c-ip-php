<?php
declare(strict_types=1);

namespace Modules\Integrations;

final class YakovlevOnecHttpError extends \RuntimeException
{
    public readonly array $details;

    public function __construct(string $operation,int $status,mixed $response,?string $plain,string $sentAt,array $profile)
    {
        parent::__construct('ONEC_SANDBOX_'.$operation.'_HTTP_'.$status);
        $error = is_array($response) ? ($response['odata.error']??$response['error']??null) : null;
        $secrets = array_filter([$profile['username']??null,$profile['password']??null],
            static fn(?string $value): bool=>$value!==null && $value!=='');
        if (count($secrets)===2) $secrets[] = base64_encode(implode(':',$secrets));

        $messages = [];
        for ($depth=0; is_array($error) && $depth<3; $depth++) {
            $message = $error['message']??null;
            if (is_array($message)) $message = $message['value']??null;
            $text = self::clean($message,$secrets);
            if ($text!==null) $messages[] = $text;
            $error = $error['innererror']??$error['innerError']??$error['internalexception']??null;
        }
        if (!$messages && $plain!==null && !str_starts_with(ltrim($plain),'<')) {
            if (($text = self::clean($plain,$secrets))!==null) $messages[] = $text;
        }
        $this->details = ['http'=>$status,'sent_at'=>$sentAt,'received_at'=>date(DATE_ATOM),
            'messages'=>array_values(array_unique($messages))];
    }

    private static function clean(mixed $value,array $secrets): ?string
    {
        if (!is_string($value) || $value==='' || !mb_check_encoding($value,'UTF-8')) return null;
        $value = str_replace($secrets,'[скрыто]',$value);
        $value = preg_replace('~\b(?:Basic|Bearer)\s+\S+~iu','[скрыто]',$value)??'';
        $value = preg_replace('~\b(?:password|пароль|token|client_secret|api[_ -]?key)\s*[:=]\s*(?:"[^"]*"|\x27[^\x27]*\x27|[^\s;,]+)~iu',
            '[скрыто]',$value)??'';
        $value = preg_replace('~https?://[^\s<>]+~iu','[адрес скрыт]',$value)??'';
        $value = trim(preg_replace('/[\p{C}\s]+/u',' ',$value)??'');
        if ($value==='') return null;
        return mb_strlen($value,'UTF-8')>600 ? mb_substr($value,0,600,'UTF-8').'…' : $value;
    }
}
