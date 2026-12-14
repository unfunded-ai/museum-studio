<?php

declare(strict_types=1);

define('STUDIO_OPS',true);
require dirname(__DIR__).'/public/app/payment_http.php';
require dirname(__DIR__).'/public/app/tax/government_tax_sources.php';
require dirname(__DIR__).'/public/app/tax/government_tax_importer.php';

function tax_cli_check(bool $condition,string $message):void
{
    if($condition)return;
    fwrite(STDERR,"Government tax update CLI failed: {$message}\n");
    exit(1);
}

$options=government_tax_cli_options(['bin','--supported','--dry-run']);
tax_cli_check($options['supported_only']===true&&$options['all']===true&&$options['dry_run']===true,'--supported --dry-run did not select every supported jurisdiction as a validation-only run');

$supported=government_tax_cli_sources($options);
tax_cli_check($supported!==[],'the supported selection returned no official sources');
foreach($supported as$state=>$source)tax_cli_check(((string)($source['support_state']??''))==='supported',"the supported selection included the unsupported jurisdiction {$state}");

$registry=government_tax_cli_sources(government_tax_cli_options(['bin','--all']));
tax_cli_check(count($registry)===51,'the official registry no longer covers all 51 United States sales-tax jurisdictions');
tax_cli_check(count($supported)<count($registry),'the supported selection was not narrower than the full official registry');

$unsupported=array_keys(array_diff_key($registry,$supported));
tax_cli_check($unsupported!==[],'every registry row claims support; scheduled runs must still prove each one against its official source');

$contradiction=false;
try{government_tax_cli_options(['bin','--supported','--jurisdiction=AL']);}
catch(GovernmentTaxImportException){$contradiction=true;}
tax_cli_check($contradiction,'the CLI accepted a contradictory jurisdiction selection');

$unknownFlag=false;
try{government_tax_cli_options(['bin','--promote-everything']);}
catch(GovernmentTaxImportException){$unknownFlag=true;}
tax_cli_check($unknownFlag,'the CLI accepted an unknown option');

fwrite(STDOUT,'PASS: the government tax update CLI selects only supported official sources ('.count($supported).' of '.count($registry).") for scheduled validation runs.\n");
