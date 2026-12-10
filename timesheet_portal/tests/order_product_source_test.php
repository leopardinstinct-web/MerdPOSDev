<?php
declare(strict_types=1);
// Isolate the parser from production config/credentials.
$dir = sys_get_temp_dir() . '/merd-source-test-' . bin2hex(random_bytes(6));
mkdir($dir);
foreach (['sheets.php','order_inventory.php'] as $file) copy(__DIR__.'/../includes/'.$file,$dir.'/'.$file);
file_put_contents($dir.'/config.php','<?php');
register_shutdown_function(function() use ($dir) {
    foreach (glob($dir.'/*') as $file) unlink($file);
    rmdir($dir);
});
require_once $dir . '/order_inventory.php';
function check(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException("FAIL " . $label);
    echo "PASS " . $label . PHP_EOL;
}
$base = ['Check'=>'IGNORE','Category'=>'Tobacco','Name'=>'Three aliases','Code_1'=>'00123','Code_2'=>'00456','Code_3'=>'00789','MX_Ceilings'=>'4','EX_Ceilings'=>'5','DX_Ceilings'=>'10','RX_Ceilings'=>'14'];
$blank = array_replace($base,['Name'=>'Blank ceiling','Code_1'=>'00011','Code_2'=>'','Code_3'=>'','MX_Ceilings'=>'']);
$invalid = array_replace($blank,['Name'=>'Invalid ceiling','Code_1'=>'00012','MX_Ceilings'=>'bad']);
$manual = array_replace($blank,['Category'=>'Tobacco Accessories','Name'=>'Accessory','Code_1'=>'00013']);
$lighter = array_replace($blank,['Category'=>'Lighters','Name'=>'Lighter','Code_1'=>'00014']);
$other = array_replace($blank,['Category'=>'Other','Name'=>'Excluded','Code_1'=>'00015']);
$rows = [$base,$blank,$invalid,$manual,$lighter,$other];
for ($i=0;$i<100;$i++) $rows[] = array_replace($blank,['Name'=>'Fixture '.$i,'Code_1'=>strval(20000+$i)]);
$fp=fopen('php://temp','w+');
fputcsv($fp,array_keys($base),',','"','');
foreach($rows as $row) fputcsv($fp,array_values($row),',','"','');
rewind($fp); $csv=stream_get_contents($fp); fclose($fp);
$parsed=order_inventory_parse($csv);
check(count($parsed)===106,'new CSV headers and ignored Check');
foreach(['MX'=>4,'ET'=>5,'DT'=>10,'RT'=>14] as $store=>$ceiling){
    $catalog=order_catalog_from_rows($store,$parsed);
    $lookup=array_column($catalog,null,'name');
    $product=$lookup['Three aliases'];
    check($product['ceiling']===$ceiling, $store.' ceiling mapped');
    foreach(['00123','00456','00789'] as $code){
        $match=order_barcode_match($catalog,$code,'AUTO');
        check($match['product']['id']===$product['id'] && $match['quantity']===1,$store.' alias '.$code);
    }
    $result=array_column(order_response_products($catalog,['AUTO'=>[$product['id']=>2],'MANUAL'=>[$lookup['Lighter']['id']=>3]]),null,'name');
    check($result['Three aliases']['order_quantity']===max(0,$ceiling-2),$store.' replenishment');
    check($result['Lighter']['order_quantity']===3 && $lookup['Accessory']['type']==='MANUAL' && !isset($lookup['Excluded']),$store.' category and explicit order qty');
    check($product['box_barcodes']===[] && $product['packaging']===null,$store.' no new box alias');
    if($store==='MX') {
        check($result['Blank ceiling']['ceiling']===0 && $result['Blank ceiling']['order_quantity']===0,'blank ceiling zero');
        check($result['Invalid ceiling']['ceiling']===null && $result['Invalid ceiling']['order_quantity']===null,'invalid ceiling excluded');
        try {order_barcode_match($catalog,'00014','AUTO'); throw new RuntimeException('wrong type accepted');} catch(InvalidArgumentException $e){echo "PASS cross-type blocked".PHP_EOL;}
    }
}
try { order_inventory_parse(str_replace('EX_Ceilings','ET_Ceilings',$csv)); throw new LogicException('wrong headers accepted'); } catch(RuntimeException $e){echo "PASS legacy headers rejected".PHP_EOL;}
echo "ALL PASS".PHP_EOL;
