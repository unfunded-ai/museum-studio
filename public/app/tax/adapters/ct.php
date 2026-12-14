<?php
declare(strict_types=1);
defined('STUDIO_OPS')||exit;
require_once __DIR__.'/state_publication.php';
function state_ct_source_contract():array{return state_publication_contract('CT');}
function state_ct_parse(array$download):array{return state_publication_parse('CT',$download);}
function state_ct_normalize(array$parsed,DateTimeImmutable$now):array{return state_publication_normalize($parsed,$now,168);}
function state_ct_validate(array$source,array$download):array{return state_publication_validate('CT',$source,$download);}
function government_tax_adapter_state_ct_v1(array$source,array$download,DateTimeImmutable$now,PaymentHttpTransport$http):array{return government_tax_adapter_state_publication('CT',$source,$download,$now);}
