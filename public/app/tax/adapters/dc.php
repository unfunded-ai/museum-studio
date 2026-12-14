<?php
declare(strict_types=1);
defined('STUDIO_OPS')||exit;
require_once __DIR__.'/state_publication.php';
function state_dc_source_contract():array{return state_publication_contract('DC');}
function state_dc_parse(array$download):array{return state_publication_parse('DC',$download);}
function state_dc_normalize(array$parsed,DateTimeImmutable$now):array{return state_publication_normalize($parsed,$now,168);}
function state_dc_validate(array$source,array$download):array{return state_publication_validate('DC',$source,$download);}
function government_tax_adapter_state_dc_v1(array$source,array$download,DateTimeImmutable$now,PaymentHttpTransport$http):array{return government_tax_adapter_state_publication('DC',$source,$download,$now);}
