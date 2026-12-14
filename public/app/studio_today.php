<?php
declare(strict_types=1);
defined('STUDIO_OPS') || exit;

function studio_today_sale_rows(int $studioId): array
{
    $q=db()->prepare('SELECT s.artwork_id,s.status,s.sold_on,s.created_at,s.artwork_minor,s.shipping_minor,s.tax_minor,s.refunded_minor,s.fee_minor,s.shipping_cost_minor,a.category FROM sales s LEFT JOIN artworks a ON a.id=s.artwork_id AND a.studio_id=s.studio_id WHERE s.studio_id=?');
    $q->execute([$studioId]);return $q->fetchAll();
}

/**
 * What happened lately on Today: the artwork history and the sales, newest
 * first. A recorded sale writes no history line of its own, so without the
 * sales Today said "Nothing recorded yet" right after a sale.
 */
function studio_today_activity(int $studioId,int $limit=5): array
{
    $q=db()->prepare('SELECT h.note,h.created_at,a.title FROM artwork_history h JOIN artworks a ON a.id=h.artwork_id AND a.deleted_at IS NULL WHERE h.studio_id=:s ORDER BY h.created_at DESC LIMIT '.max(1,$limit));
    $q->execute(['s'=>$studioId]);$rows=$q->fetchAll();
    $q=db()->prepare("SELECT s.status,s.created_at,s.paid_at,a.title,c.name buyer FROM sales s JOIN artworks a ON a.id=s.artwork_id AND a.studio_id=s.studio_id AND a.deleted_at IS NULL LEFT JOIN contacts c ON c.id=s.contact_id AND c.studio_id=s.studio_id WHERE s.studio_id=:s AND s.status IN ('paid','unpaid','refunded') ORDER BY COALESCE(s.paid_at,s.created_at) DESC LIMIT ".max(1,$limit));
    $q->execute(['s'=>$studioId]);
    foreach($q->fetchAll() as $sale){
        $buyer=trim((string)($sale['buyer']??''));
        $note=match((string)$sale['status']){
            'paid'=>$buyer!==''?t('today.activity.sold_to','Sold to {buyer}.',['buyer'=>$buyer]):t('today.activity.sold','Sold.'),
            'refunded'=>t('today.activity.refunded','The sale was refunded.'),
            default=>$buyer!==''?t('today.activity.awaiting_from','Sale recorded, waiting for payment from {buyer}.',['buyer'=>$buyer]):t('today.activity.awaiting','Sale recorded, waiting for payment.'),
        };
        $rows[]=['note'=>$note,'created_at'=>(string)($sale['paid_at']?:$sale['created_at']),'title'=>$sale['title']];
    }
    usort($rows,static fn(array $a,array $b):int=>strcmp((string)$b['created_at'],(string)$a['created_at']));
    return array_slice($rows,0,max(1,$limit));
}

function studio_today_inventory(array $artworks,array $sales): array
{
    $sold=[];
    foreach($sales as $sale)if($sale['status']==='paid')$sold[(int)$sale['artwork_id']]=true;
    $counts=['available'=>0,'reserved'=>0,'sold'=>0,'draft'=>0];$available=[];$forSale=[];
    foreach($artworks as $work){
        $state=isset($sold[(int)$work['id']])?'sold':artwork_inventory_state($work);
        // For sale means a collector could buy it: published, shown on the site and available.
        // A published work hidden from the site is one only the artist can see.
        if($state==='available' && empty($work['public_site_visible']))$state='draft';
        $counts[$state]++;
        if($state==='available')$forSale[]=$work;
        if($state!=='sold' && ($work['availability_status']??'')==='available')$available[]=$work;
    }
    // Every "for sale" number on Today is count($forSale), which is also counts['available'].
    return ['counts'=>$counts,'available'=>$available,'for_sale'=>$forSale,
        'asking'=>array_sum(array_column($available,'price_minor')),
        'shipping'=>array_sum(array_column($available,'shipping_cost_minor'))];
}

function studio_today_sales(array $sales,int $year,int $currentYear,string $currency,int $studioId):array
{
    $months=[];$years=[$currentYear,$currentYear-1,$currentYear-2];
    foreach(['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'] as $i=>$label){
        $empty=['value_minor'=>0,'count'=>0];$months[$i+1]=['month'=>$i+1,'label'=>$label,'painting'=>$empty,'sculpture'=>$empty,'other'=>$empty];
    }
    $money=['artwork_sales_minor'=>0,'pending_minor'=>0,'fees_minor'=>0,'refunds_minor'=>0,'after_fees_minor'=>0,'paid_sales'=>0];
    foreach($sales as $sale){
        if($sale['status']==='unpaid')$money['pending_minor']+=(int)$sale['artwork_minor']+(int)($sale['shipping_minor']??0)+(int)($sale['tax_minor']??0);
        if($sale['status']!=='paid')continue;
        $date=studio_format_date('Y-m-d',(string)($sale['sold_on']?:$sale['created_at']),$studioId);
        if($date==='')continue;
        $saleYear=(int)substr($date,0,4);$years[]=$saleYear;
        if($saleYear!==$year)continue;
        $month=(int)substr($date,5,2);$category=strtolower(trim((string)($sale['category']??'')));
        if(!in_array($category,['painting','sculpture'],true))$category='other';
        $months[$month][$category]['value_minor']+=(int)$sale['artwork_minor'];$months[$month][$category]['count']++;
        $money['artwork_sales_minor']+=(int)$sale['artwork_minor'];$money['fees_minor']+=(int)($sale['fee_minor']??0);$money['paid_sales']++;$money['refunds_minor']+=(int)($sale['refunded_minor']??0);
    }
    $money['after_fees_minor']=max(0,$money['artwork_sales_minor']-$money['fees_minor']-$money['refunds_minor']);
    $years=array_values(array_unique($years));rsort($years,SORT_NUMERIC);
    return ['year'=>$year,'currency'=>$currency,'years'=>$years,'months'=>array_values($months),'money'=>$money];
}

// Group by the artist's civil sale date, including legacy UTC-only sales.
function studio_statistics_calendar(array $sales,int $year,int $studioId):array
{
    $kept=$missed=array_fill(1,12,0);$totals=['c'=>0,'kept'=>0,'avg_sale'=>0];$gross=0;$lastYear=0;$weeks=[];
    $day=(int)studio_format_date('z',time(),$studioId);
    foreach($sales as $sale){
        $date=studio_format_date('Y-m-d',(string)($sale['sold_on']?:$sale['created_at']),$studioId);
        if($date==='')continue;$civil=new DateTimeImmutable($date,new DateTimeZone('UTC'));$saleYear=(int)$civil->format('Y');$month=(int)$civil->format('n');
        $value=(int)$sale['artwork_minor']+($sale['shipping_cost_minor']===null?-(int)$sale['shipping_minor']:(int)$sale['shipping_minor']-(int)$sale['shipping_cost_minor'])-(int)$sale['fee_minor']-(int)$sale['refunded_minor'];
        if($sale['status']!=='paid'){if($saleYear===$year)$missed[$month]+=(int)$sale['artwork_minor'];continue;}
        if($saleYear===$year-1&&(int)$civil->format('z')<=$day)$lastYear+=$value;
        if($saleYear!==$year)continue;
        $kept[$month]+=$value;$totals['c']++;$totals['kept']+=$value;$gross+=(int)$sale['artwork_minor'];
        $wk=$civil->format('oW');if(!isset($weeks[$wk]))$weeks[$wk]=['wk'=>$wk,'c'=>0,'a'=>$date,'b'=>$date];
        $weeks[$wk]['c']++;$weeks[$wk]['a']=min($weeks[$wk]['a'],$date);$weeks[$wk]['b']=max($weeks[$wk]['b'],$date);
    }
    $kept=array_map(static fn($v)=>max(0,$v),$kept);$missed=array_map(static fn($v)=>max(0,$v),$missed);$lastYear=max(0,$lastYear);
    $totals['avg_sale']=$totals['c']?$gross/$totals['c']:0;
    usort($weeks,static fn($a,$b)=>($b['c']<=>$a['c'])?:strcmp($b['wk'],$a['wk']));$week=$weeks[0]??[];
    return compact('kept','missed','totals','lastYear','week');
}
