<?php
declare(strict_types=1);

namespace Modules\Integrations;

/** Operator-selected HTTPS publication for the working Yakovlev database. */
final class YakovlevCorporateEndpoint
{
    private function __construct(
        public readonly string $base,
        private readonly string $caFile,
        private readonly bool $allowWrites,
        private readonly bool $allowRentalClosing = false
    ) {}

    public static function configured(): ?self
    {
        $mode = getenv('IPPHP_YAKOVLEV_ODATA', true);
        if ($mode === false || $mode === '') return null;
        if (PHP_OS_FAMILY !== 'Linux' || getenv('APP_STAND') !== 'ui'
            || !in_array($mode, ['corporate-read', 'corporate-read-write'], true)) {
            throw new \RuntimeException('YAKOVLEV_CORPORATE_CONFIG');
        }
        $base = getenv('IPPHP_YAKOVLEV_ODATA_BASE', true);
        $caFile = getenv('IPPHP_YAKOVLEV_ODATA_CA', true);
        $label = '[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?';
        if ($base === false || strlen($base) > 512
            || !preg_match('~\Ahttps://('.$label.'(?:\.'.$label.')*)(?::443)?/yakovlev(?:/odata/standard\.odata)?/?\z~D', $base, $match)
            || strlen($match[1]) > 253 || $caFile === false
            || !preg_match('~\A/(?:[A-Za-z0-9_.-]+/)*[A-Za-z0-9_.-]+\z~D', $caFile)) {
            throw new \RuntimeException('YAKOVLEV_CORPORATE_CONFIG');
        }
        $url = 'https://'.strtolower($match[1]).'/yakovlev/odata/standard.odata/';
        return new self($url, $caFile, $mode === 'corporate-read-write');
    }

    public function rentalClosing(string $month,array $admission): self
    {
        if (($admission['rental_upd_month'] ?? null)!==$month || ($admission['base'] ?? null)!==$this->base) {
            throw new \RuntimeException('YAKOVLEV_RENT_UPD_ADMISSION');
        }
        return new self($this->base,$this->caFile,false,true);
    }

    public function requireMethod(string $method,?string $group=null): void
    {
        if ($method !== 'GET' && !$this->allowWrites
            && !($this->allowRentalClosing && in_array($group,['sale','upd'],true))) {
            throw new \RuntimeException('YAKOVLEV_CORPORATE_WRITE_NOT_ENABLED', 403);
        }
    }

    public function curlOptions(): array
    {
        $certificate = @lstat($this->caFile);
        if (!$certificate || realpath($this->caFile) !== $this->caFile
            || $certificate['uid'] !== 0 || ($certificate['mode'] & 0022) !== 0
            || !is_file($this->caFile) || !is_readable($this->caFile)
            || $certificate['size'] < 1 || $certificate['size'] > 2097152) {
            throw new \RuntimeException('YAKOVLEV_CORPORATE_CA_UNAVAILABLE');
        }
        for ($path = dirname($this->caFile); ; $path = dirname($path)) {
            $directory = @lstat($path);
            if (!$directory || $directory['uid'] !== 0 || ($directory['mode'] & 0022) !== 0) {
                throw new \RuntimeException('YAKOVLEV_CORPORATE_CA_UNAVAILABLE');
            }
            if ($path === '/') break;
        }
        return [
            CURLOPT_CAINFO => $this->caFile,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => false,
        ];
    }
}
