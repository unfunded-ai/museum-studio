<?php
declare(strict_types=1);
defined('STUDIO_OPS')||exit;
require_once __DIR__.'/state_publication.php';
function state_ma_source_contract():array{return state_publication_contract('MA');}
function state_ma_parse(array$download):array{return state_publication_parse('MA',$download);}
function state_ma_normalize(array$parsed,DateTimeImmutable$now):array{return state_publication_normalize($parsed,$now,168);}
function state_ma_validate(array$source,array$download):array{return state_publication_validate('MA',$source,$download);}
function government_tax_adapter_state_ma_v1(array$source,array$download,DateTimeImmutable$now,PaymentHttpTransport$http):array{return government_tax_adapter_state_publication('MA',$source,$download,$now);}
