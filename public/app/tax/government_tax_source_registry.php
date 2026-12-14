<?php

declare(strict_types=1);

defined('STUDIO_OPS')||exit;

$sstLanding='https://www.streamlinedsalestax.org/Shared-Pages/rate-and-boundary-files';
$sstRates='https://www.streamlinedsalestax.org/ratesandboundry/Rates/';
$sstBoundaries='https://www.streamlinedsalestax.org/ratesandboundry/Boundary/';
$sst=['AR','GA','IN','IA','KS','KY','MI','MN','NE','NV','NJ','NC','ND','OH','OK','RI','SD','TN','UT','VT','WA','WV','WI','WY'];
$specific=[
    'AL'=>['Alabama Department of Revenue','https://www.revenue.alabama.gov/division/sales-use/','csv_or_lookup','official_state_local','download the department locality-rate artifact or retain its official address-lookup result'],
    'AK'=>['Alaska Remote Seller Sales Tax Commission','https://arsstc.org/business-sellers/','api_or_publication','official_local_destination','retain the commission destination-lookup response and published local rate effective date'],
    'AZ'=>['Arizona Department of Revenue','https://azdor.gov/business/transaction-privilege-tax/tax-rate-table','csv_or_publication','official_state_local','download the current monthly All Business Classifications CSV and archive table'],
    'CA'=>['California Department of Tax and Fee Administration','https://cdtfa.ca.gov/taxes-and-fees/sales-use-tax-rates.htm','open_data_api','official_address','download the current effective-rate XLSX and verify against the official address lookup/open dataset'],
    'CO'=>['Colorado Department of Revenue','https://tax.colorado.gov/','api_or_lookup','official_address','retain the official GIS address result and current DR 1002 state-administered locality publication'],
    'CT'=>['Connecticut Department of Revenue Services','https://portal.ct.gov/drs/sales-tax/tax-information','publication','state_rule','capture the current DRS state-rate publication; Connecticut declares no additional local sales tax'],
    'DC'=>['District of Columbia Office of Tax and Revenue','https://otr.cfo.dc.gov/page/sales-use-tax','publication','district_rule','capture the current OTR district-rate and product-taxability publication'],
    'FL'=>['Florida Department of Revenue','https://pointmatch.floridarevenue.com/Default.aspx','database_export','official_address','download the Master Address List, change log and discretionary surtax table from the DOR database'],
    'HI'=>['Hawaii Department of Taxation','https://tax.hawaii.gov/get/','publication','district_rule','capture the current GET activity rates, county surcharge rates and stated effective dates'],
    'ID'=>['Idaho State Tax Commission','https://tax.idaho.gov/taxes/sales-use/online-guide/','publication_or_lookup','official_state_local','capture the commission sales/use rate guide and any official local-option publication'],
    'IL'=>['Illinois Department of Revenue','https://tax.illinois.gov/research/taxrates.html','publication_or_lookup','official_address','download the current machine-readable address-specific destination-rate files'],
    'LA'=>['Louisiana Department of Revenue','https://revenue.louisiana.gov/businesses/general-sales-and-use-taxes/general-sales-use-tax/','publication_or_lookup','official_local_destination','capture the current LDR state publication; keep local checkout unsupported until an official local boundary artifact is verified'],
    'ME'=>['Maine Revenue Services','https://www.maine.gov/revenue/taxes/sales-use-service-provider-tax','publication','state_rule','capture the current Maine Revenue Services sales-tax rate publication'],
    'MD'=>['Comptroller of Maryland','https://services.marylandcomptroller.gov/taxes/en/sales-and-use-tax?id=kb_article_view&sysparm_article=KB0010107','publication','state_rule','capture the current Comptroller sales/use tax guidance and effective-date notices'],
    'MA'=>['Massachusetts Department of Revenue','https://www.mass.gov/guides/sales-and-use-tax','publication','state_rule','capture the current Department of Revenue sales/use tax guide and updated date'],
    'MS'=>['Mississippi Department of Revenue','https://www.dor.ms.gov/business/sales-use-tax/sales-tax-rates','publication','official_state_local','capture the current DOR product-rate publication and any official local additions'],
    'MO'=>['Missouri Department of Revenue','https://dor.mo.gov/taxation/business/tax-types/sales-use/','publication_or_lookup','official_address','download the current quarterly DOR rate, boundary, jurisdiction and total-rate databases'],
    'NM'=>['New Mexico Taxation and Revenue Department','https://www.tax.newmexico.gov/businesses/gross-receipts-overview/','publication','official_state_local','download the current GRT tax tables and official GIS data files/location codes'],
    'NY'=>['New York State Department of Taxation and Finance','https://www.tax.ny.gov/bus/st/rates.htm','address_lookup','official_address','retain the official address-lookup result and current jurisdiction-rate publications; do not infer from ZIP alone'],
    'PA'=>['Pennsylvania Department of Revenue','https://www.pa.gov/agencies/revenue/resources/tax-types-and-information/sales-use-and-hotel-occupancy-tax','publication','official_state_local','capture the current Department of Revenue state and local sales/use tax publication'],
    'SC'=>['South Carolina Department of Revenue','https://dor.sc.gov/sales-use-tax-index/sales-tax','publication_or_lookup','official_state_local','capture the current SCDOR state/local rate publication or official locality lookup result'],
    'TX'=>['Texas Comptroller of Public Accounts','https://comptroller.texas.gov/taxes/sales/','quarterly_file_or_lookup','official_address','download the Comptroller quarterly local-rate files and verify against the official address locator'],
    'VA'=>['Virginia Department of Taxation','https://www.tax.virginia.gov/retail-sales-and-use-tax','publication','official_state_local','download the current sales-tax rates and locality-codes spreadsheet'],
];
$zero=[
    'DE'=>['Delaware Division of Revenue','https://revenue.delaware.gov/business-tax-forms/doing-business-in-delaware/step-4-gross-receipts-taxes/','capture the official statement that Delaware imposes no state or local sales tax'],
    'MT'=>['Montana Department of Revenue','https://revenue.mt.gov/taxes/general-sales-tax','capture the official general-sales-tax policy and monitor enumerated special taxes'],
    'NH'=>['New Hampshire General Court','https://gc.nh.gov/rsa/html/V/78-D/78-D-1.htm','capture the current official statute stating New Hampshire does not impose sales tax on purchases of goods and services'],
    'OR'=>['Oregon Department of Revenue','https://www.oregon.gov/dor/programs/businesses/Pages/sales-tax.aspx','capture the official Sales Tax in Oregon policy and monitor enumerated special taxes'],
];
$order=['AL','AK','AZ','AR','CA','CO','CT','DE','DC','FL','GA','HI','ID','IL','IN','IA','KS','KY','LA','ME','MD','MA','MI','MN','MS','MO','MT','NE','NV','NH','NJ','NM','NY','NC','ND','OH','OK','OR','PA','RI','SC','SD','TN','TX','UT','VT','VA','WA','WV','WI','WY'];
$sources=[];
foreach($order as$state){
    if(in_array($state,$sst,true)){
        $sources[$state]=['source_key'=>'sst-'.strtolower($state),'jurisdiction_code'=>$state,'source_owner'=>'Streamlined Sales Tax Governing Board','landing_url'=>$sstLanding,'data_url'=>$sstRates,'rate_directory_url'=>$sstRates,'boundary_directory_url'=>$sstBoundaries,'taxability_api_url'=>'https://sst.streamlinedsalestax.org/api/','format'=>'sst_rate_boundary_files','cadence_hours'=>24,'freshness_limit_hours'=>2304,'boundary_method'=>'sst_zip_plus4','importer_id'=>'streamlined-v1','retrieval_route'=>'discover the newest official quarterly rate and boundary files and the current state-published Taxability Matrix; never assume a static version','max_download_bytes'=>536870912,'support_state'=>'configured'];
    }elseif(isset($zero[$state])){
        [$owner,$url,$route]=$zero[$state];$sources[$state]=['source_key'=>'zero-'.strtolower($state),'jurisdiction_code'=>$state,'source_owner'=>$owner,'landing_url'=>$url,'data_url'=>$url,'format'=>'official_policy','cadence_hours'=>24,'freshness_limit_hours'=>720,'boundary_method'=>'none','importer_id'=>'no-general-sales-tax-v1','retrieval_route'=>$route,'support_state'=>'supported'];
    }else{
        [$owner,$url,$format,$boundary,$route]=$specific[$state];$sources[$state]=['source_key'=>'official-'.strtolower($state),'jurisdiction_code'=>$state,'source_owner'=>$owner,'landing_url'=>$url,'data_url'=>null,'format'=>$format,'cadence_hours'=>24,'freshness_limit_hours'=>168,'boundary_method'=>$boundary,'importer_id'=>'state-'.strtolower($state).'-v1','retrieval_route'=>$route,'support_state'=>'unsupported'];
    }
}
// www.maine.gov has refused cloud servers (CloudFront 403) since 15 Oct 2026; read the enacted rate from the Maine Revised Statutes.
$sources['ME']['data_url']='https://legislature.maine.gov/statutes/36/title36sec1811.html';
$sources['ME']['retrieval_route']='capture the current general sales tax rate enacted in 36 M.R.S. section 1811 (Maine Revised Statutes); the Maine Revenue Services rate publication is the landing page';
$sources['MD']['data_url']='https://mgaleg.maryland.gov/mgawebsite/Laws/StatuteText?article=gtg&section=11-104';
$sources['MA']['data_url']='https://malegislature.gov/Laws/GeneralLaws/PartI/TitleIX/Chapter64H/Section2';
foreach(['CT','DC','ME','MD','MA']as$state){$sources[$state]['data_url']??=$sources[$state]['landing_url'];$sources[$state]['support_state']='supported';}
return$sources;
