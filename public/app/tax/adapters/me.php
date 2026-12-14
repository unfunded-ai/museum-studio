<?php
declare(strict_types=1);
defined('STUDIO_OPS')||exit;
require_once __DIR__.'/state_publication.php';
function state_me_source_contract():array{return state_publication_contract('ME');}
function state_me_parse(array$download):array{return state_publication_parse('ME',$download);}
function state_me_normalize(array$parsed,DateTimeImmutable$now):array{return state_publication_normalize($parsed,$now,168);}
function state_me_validate(array$source,array$download):array{return state_publication_validate('ME',$source,$download);}
function government_tax_adapter_state_me_v1(array$source,array$download,DateTimeImmutable$now,PaymentHttpTransport$http):array{return government_tax_adapter_state_publication('ME',$source,$download,$now);}
