<?php
declare(strict_types=1);
defined('STUDIO_OPS') || exit;

function studio_tax_service_quote(PDO $pdo,int $studioId,array $buyer,int $artwork,int $shipping,bool $collect,DateTimeImmutable $now,string $currency,string $token):array
{
    if(preg_match('/^[a-f0-9]{32,128}$/',$token)!==1)throw new InvalidArgumentException('Reload the artwork page before starting checkout.');
    // Outside the United States the price already includes the rate the artist typed under Selling (issue #676).
    if(studio_tax_profile_is_international(studio_tax_load_profile($pdo,$studioId)))return government_tax_international_declared_quote($pdo,$studioId,$buyer,$artwork,$shipping,$collect);
    // In the United States, the sales tax rate the artist typed under Selling.
    if(studio_tax_uses_typed_us_rate(studio_tax_load_profile($pdo,$studioId),studio_tax_selected_provider($studioId))&&studio_tax_international_rate($pdo,$studioId)['rate']!==null)return government_tax_us_typed_rate_quote($pdo,$studioId,$buyer,$artwork,$shipping,$collect);
    return government_tax_quote($pdo,$studioId,$buyer,$artwork,$shipping,$collect,$now);
}
