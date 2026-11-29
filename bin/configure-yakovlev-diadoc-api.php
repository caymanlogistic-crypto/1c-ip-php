<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

use Modules\Integrations\{Config,YakovlevDiadocApi};

if (PHP_SAPI!=='cli' || getenv('APP_STAND')) exit(2);
try {
    $profile = json_decode(stream_get_contents(STDIN,16385),true,4,JSON_THROW_ON_ERROR);
    if (!is_array($profile) || count($profile)!==3 || array_diff(array_keys($profile),['client_id','client_secret','refresh_token'])
        || !YakovlevDiadocApi::local(profile:$profile)) throw new RuntimeException();
    Config::saveProfile('diadoc',YakovlevDiadocApi::PROFILE,$profile);
    echo "Локальный профиль Диадока сохранён.\n";
} catch (Throwable) {
    fwrite(STDERR,"Не удалось сохранить локальный профиль Диадока.\n");
    exit(1);
}
