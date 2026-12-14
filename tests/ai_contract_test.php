<?php

declare(strict_types=1);

define('STUDIO_OPS', true);
require dirname(__DIR__) . '/public/app/ai.php';

function expect_failure(callable $test, string $message): void
{
    try {
        $test();
    } catch (InvalidArgumentException) {
        return;
    }
    throw new RuntimeException($message);
}

$valid = [
    'catalog_caption' => str_repeat('A', 90),
    'public_description' => str_repeat('B', 240),
    'keywords' => ['abstract painting', 'contemporary art'],
    'slug' => 'test-work',
    'seo_title' => 'Test Work | Contemporary Painting',
    'seo_description' => str_repeat('C', 80),
    'visual_interpretation' => str_repeat('D', 140),
    'readiness_checks' => ['Title supplied by artist', 'Dimensions supplied by artist'],
    'warnings' => [],
];

$validated = validate_ai_completion_output($valid);
$concise=$valid;
$concise['catalog_caption']='Two small figures, almost close enough to touch.';
$concise['public_description']='One figure leans towards the other, as if waiting for an answer. There is something tender in the small space that remains between them.';
validate_ai_completion_output($concise);
foreach(['catalog_caption','public_description'] as $field){
    $empty=$concise;$empty[$field]=' ';
    expect_failure(static fn()=>validate_ai_completion_output($empty),'Empty artwork writing was accepted.');
}
$nothingToCheck=$valid;
$nothingToCheck['readiness_checks']=[];
if(validate_ai_completion_output($nothingToCheck)['readiness_checks']!==[])
    throw new RuntimeException('An artwork with no unresolved questions was rejected.');
foreach (["\u{2013}", "\u{2014}", "\u{2015}"] as $dash) {
    foreach (['catalog_caption', 'public_description', 'seo_title', 'seo_description', 'visual_interpretation', 'keywords', 'readiness_checks', 'warnings'] as $field) {
        $invalid = $valid;
        if (is_array($invalid[$field])) {
            $invalid[$field] = ['A phrase' . $dash . 'with forbidden punctuation'];
        } else {
            $invalid[$field] .= $dash;
        }
        expect_failure(static fn()=>validate_ai_completion_output($invalid), $field . ' accepted an em dash.');
    }
}
foreach (['catalog_caption'=>250, 'public_description'=>1000] as $field=>$max) {
    $boundary = $valid;
    $boundary[$field] = str_repeat('é', $max);
    validate_ai_completion_output($boundary);
    $boundary[$field] .= 'x';
    expect_failure(static fn()=>validate_ai_completion_output($boundary), $field . ' exceeded its character limit.');
}
if ($validated['slug'] !== 'test-work') {
    throw new RuntimeException('The valid AI contract was not preserved.');
}

expect_failure(static function () use ($valid): void {
    validate_ai_completion_output($valid + ['title' => 'Invented title']);
}, 'A factual title field was not rejected.');

expect_failure(static function () use ($valid): void {
    $invalid = $valid;
    $invalid['slug'] = 'Not A Slug';
    validate_ai_completion_output($invalid);
}, 'An invalid slug was not rejected.');

expect_failure(static function () use ($valid): void {
    $invalid = $valid;
    unset($invalid['warnings']);
    validate_ai_completion_output($invalid);
}, 'A missing contract field was not rejected.');

$artwork=[
    'images'=>[['storage_path'=>'uploads/1/front.jpg'],['storage_path'=>'uploads/1/detail.jpg']],
    'title'=>'Artist supplied title','inventory_id'=>'SO-000001','category'=>'Painting','year_created'=>2026,
    'height'=>'24.00','width'=>'18.00','depth'=>'1.50','dimension_unit'=>'in','medium_materials'=>'Acrylic on canvas',
    'support_materials'=>'Canvas','edition_text'=>'Unique','weight'=>'7.00','weight_unit'=>'lb','price_minor'=>185000,
    'shipping_cost_minor'=>17000,'availability_status'=>'available','concept_note'=>'Artist note','ai_guidance'=>'Keep it restrained.',
];
$payload=build_ai_completion_payload($artwork);
if($payload['primary_image_path']!=='uploads/1/front.jpg'||str_contains(json_encode($payload),'detail.jpg'))throw new RuntimeException('The AI payload did not isolate the primary image.');
foreach(['title','inventory_id','price_minor','shipping_cost_minor','availability_status'] as $fact)if(!array_key_exists($fact,$payload['factual_context']))throw new RuntimeException('The AI payload omitted a protected factual field: '.$fact);

// The art-reference pack must fit real intake notes and remain separate from
// artist data. It must never enlarge the image/privacy or output-field contract.
foreach (['Painting','Sculpture','Photography','Drawing','Collage'] as $category) {
    $referenceWork=$artwork;
    $referenceWork['category']=$category;
    $referenceWork['concept_note']=str_repeat('A',1200);
    $referenceWork['subject_text']='Interrupted portrait';
    $referenceWork['style_tags']='Figurative';
    $referenceWork['internal_notes']='PRIVATE-RECORD-CONTROL';
    $request=artwork_ai_request_payload($referenceWork,['data_url'=>'data:image/jpeg;base64,MAIN-IMAGE-CONTROL']);
    $serialized=json_encode($request,JSON_THROW_ON_ERROR);
    if(!str_contains($request['instructions'],'MUSEUM ART REFERENCE')||str_contains($serialized,'PRIVATE-RECORD-CONTROL')||str_contains($serialized,'detail.jpg'))
        throw new RuntimeException('Reference context failed the knowledge/privacy boundary.');
    if(count($request['input'][0]['content'])!==2||$request['store']!==false)
        throw new RuntimeException('Reference context changed primary-image-only or retention behavior.');
    $facts=json_decode($request['input'][0]['content'][0]['text'],true,flags:JSON_THROW_ON_ERROR)['artist_supplied_facts'];
    if($facts['subject']!=='Interrupted portrait'||$facts['styles']!=='Figurative')
        throw new RuntimeException('Artist classification was lost from the expert request.');
}

echo "AI completion contract tests passed.\n";
