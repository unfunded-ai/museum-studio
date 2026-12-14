<?php
declare(strict_types=1);
defined('STUDIO_OPS')||exit;
require_once __DIR__.'/state_publication.php';
function state_md_source_contract():array{return state_publication_contract('MD');}
function state_md_parse(array$download):array{return state_publication_parse('MD',$download);}
function state_md_normalize(array$parsed,DateTimeImmutable$now):array{return state_publication_normalize($parsed,$now,168);}
function state_md_validate(array$source,array$download):array{return state_publication_validate('MD',$source,$download);}
function government_tax_adapter_state_md_v1(array$source,array$download,DateTimeImmutable$now,PaymentHttpTransport$http):array{return government_tax_adapter_state_publication('MD',$source,$download,$now);}
