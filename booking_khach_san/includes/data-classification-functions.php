<?php
function currentDataEnvironment(): string
{
    $configured=strtolower(trim((string)(getenv('BOOKINGONE_DATA_ENV') ?: ($_ENV['BOOKINGONE_DATA_ENV'] ?? ''))));
    if(in_array($configured,['production','staging','test','simulation'],true))return $configured;
    $host=strtolower((string)($_SERVER['HTTP_HOST']??''));
    return ($host===''||str_contains($host,'localhost')||str_contains($host,'127.0.0.1'))?'staging':'production';
}
function currentTransactionSource(): string { return 'website'; }
function currentVerificationStatus(): string { return 'chua_xac_minh'; }
