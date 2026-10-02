<?php

declare(strict_types=1);
namespace NimblePlugins\LeadToCash\REST;
final class BackupScheduler { public const HOOK='nimble_ltc_scheduled_backup'; public static function reschedule(array $s):void { wp_clear_scheduled_hook(self::HOOK); if(empty($s['enabled'])||$s['interval']==='manual')return; $map=array('daily'=>'daily','weekly'=>'weekly','monthly'=>'monthly'); $rec=$map[$s['interval']]??'daily'; [$h,$m]=array_map('intval',explode(':',$s['time'])); $tz=wp_timezone(); $dt=new \DateTimeImmutable('today',$tz); $dt=$dt->setTime($h,$m); if($dt<=new \DateTimeImmutable('now',$tz))$dt=$dt->modify('+1 day'); wp_schedule_event($dt->getTimestamp(),$rec,self::HOOK); } }
