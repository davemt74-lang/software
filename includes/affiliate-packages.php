<?php
declare(strict_types=1);

/** Small uncompressed ZIP of the distributed connector files. Works without ext-zip. */
function aff_connector_package(string $platform,array $configuration): string
{
    $files=match($platform){
        'woocommerce'=>['vp3-affiliate/vp3-affiliate.php','vp3-affiliate/campaign-test.php'],
        'shopify'=>['shopify.app.toml','package.json','INSTALL.txt','extensions/vp3-affiliate/shopify.extension.toml',
            'extensions/vp3-affiliate/blocks/attribution.liquid','extensions/vp3-affiliate/assets/vp3-click.js','extensions/vp3-affiliate/locales/en.default.json'],
        default=>throw new InvalidArgumentException('Unknown connector.')
    };
    $data='';$directory='';
    foreach($files as $name){
        $source=file_get_contents(dirname(__DIR__).'/integrations/'.$platform.'/'.$name);
        if($source===false)throw new RuntimeException('Connector package is incomplete.');
        if($name==='shopify.app.toml')$source=strtr($source,$configuration);
        $len=strlen($source);$crc=crc32($source);$pathLength=strlen($name);$offset=strlen($data);
        $data.=pack('VvvvvvVVVvv',0x04034b50,20,0,0,0,33,$crc,$len,$len,$pathLength,0).$name.$source;
        $directory.=pack('VvvvvvvVVVvvvvvVV',0x02014b50,20,20,0,0,0,33,$crc,$len,$len,$pathLength,0,0,0,0,0,$offset).$name;
    }
    return $data.$directory.pack('VvvvvVVv',0x06054b50,0,0,count($files),count($files),strlen($directory),strlen($data),0);
}
