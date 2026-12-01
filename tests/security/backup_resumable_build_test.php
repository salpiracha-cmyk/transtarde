<?php
declare(strict_types=1);
$fixture=realpath(sys_get_temp_dir()).'/tt-batch-'.bin2hex(random_bytes(8));
mkdir($fixture,0700);mkdir($fixture.'/app',0700);$root=$fixture.'/app/..';
mkdir($root.'/work',0700);define('TT_DATA_DIR',$root);
require __DIR__.'/../../backup_lib.php';
require __DIR__.'/../../scripts/backup_permissions_history.php';
function tt_ensure_data_dir():void{}
function batch_check($ok,$label){if(!$ok)throw new RuntimeException($label);}
function batch_clean($path){if(is_dir($path)){foreach(scandir($path)as$n)if($n!=='.'&&$n!=='..')batch_clean($path.'/'.$n);rmdir($path);}else unlink($path);}
try{
 file_put_contents($root.'/auth.json','{"users":[]}');file_put_contents($root.'/large.pdf',str_repeat('source document ',200000));file_put_contents($root.'/code.php','<?php '.str_repeat('// fixture software text'.PHP_EOL,10000));
 $telegram='telegram-reports/'.str_repeat('a',48).'.pdf';mkdir($root.'/telegram-reports',0700);
 file_put_contents($root.'/'.$telegram,'%PDF-1.4 temporary delivery copy');
 $reportHash=hash_file('sha256',$root.'/'.$telegram);
 $source=fn()=>[['Accounts/report.csv'=>str_repeat("date,amount\n",1000)],[],['auth.json'=>$root.'/auth.json',$telegram=>$root.'/'.$telegram],['code.php'=>$root.'/code.php'],['Documents/large.pdf'=>$root.'/large.pdf']];
 tt_backup_build_init($root.'/work','full',$source);
 // Normal application writes after capture must not abort or alter recovery.
 $originalAuth=hash_file('sha256',$root.'/auth.json');
 file_put_contents($root.'/auth.json','{"users":[{"name":"later user"}]}');
 unlink($root.'/'.$telegram);
 $plan=tt_backup_build_state($root.'/work');
 $stagedReport=array_values(array_filter($plan['files'],static fn($file)=>in_array('System_Recovery/private/'.$telegram,$file['logical'],true)))[0];
 // The same bytes can acquire a different inode between worker runs.
 copy($stagedReport['path'],$root.'/same-bytes');rename($root.'/same-bytes',$stagedReport['path']);
 $password='fixture-batch-password';$steps=0;
 do{$path=tt_backup_build_step($root.'/work',$password,1048576);$steps++;if($steps>30)throw new RuntimeException('Unbounded work');}while($path===null);
 batch_check($steps>2,'Archive must span several requests');$captured=tt_backup_verify_full($path,$password);batch_check($captured['encryptedEntries']['System_Recovery/private/auth.json']['sha256']===$originalAuth,'Mutable records retain captured bytes after live changes');$manifest=tt_backup_verify_full($path,$password);batch_check($manifest['encryptedEntries']['Documents/large.pdf']['sha256']===hash_file('sha256',$root.'/large.pdf'),'Full source hash preserved');
 batch_check(($manifest['encryptedEntries']['Application_Code/code.php']['chunks'][0]['compression']??'')==='deflate','Software text compressed before encryption');
 batch_check($manifest['encryptedEntries']['System_Recovery/private/'.$telegram]['sha256']===$reportHash,'Expired original and byte-identical stage replacement retain the captured PDF');
 batch_check(count($manifest['encryptedEntries']['Documents/large.pdf']['chunks'])>1,'Large source chunked');batch_check(!str_contains(file_get_contents($root.'/work/build-plan.json'),$password),'No persisted recovery password');
 $lock=tt_backup_work_lock();batch_check(is_resource($lock)&&tt_backup_work_lock()===null,'Cross-scope generation exclusion');flock($lock,LOCK_UN);fclose($lock);
 file_put_contents($root.'/'.$telegram,'%PDF-1.4 temporary delivery copy');
 tt_backup_build_init($root.'/work','full',$source);tt_backup_build_step($root.'/work',$password,1);file_put_contents($root.'/large.pdf','changed');$failed=false;try{tt_backup_build_step($root.'/work',$password);}catch(TT_BackupSourceChanged $error){$failed=$error->source['entry']==='Documents/large.pdf'&&$error->source['staged']===false;}batch_check($failed,'Changing a canonical document cannot become a verified backup');
 tt_backup_build_init($root.'/work','full',$source);
 $plan=tt_backup_build_state($root.'/work');$staged=$plan['files'][0]['path'];
 file_put_contents($root.'/different-bytes',str_repeat('z',filesize($staged)));rename($root.'/different-bytes',$staged);
 $failed=false;try{tt_backup_build_step($root.'/work',$password);}catch(TT_BackupSourceChanged $error){$failed=$error->source['staged']===true;}batch_check($failed,'A same-size replacement with different bytes is refused');
 echo "PASS bounded archive continuation, full decrypt/hash, source-change refusal and global generation lock\n";

 $interrupted=$root.'/interrupted';mkdir($interrupted,0700);
 symlink($root.'/auth.json',$root.'/invalid-source.json');
 $interruptedSources=fn()=>[['Accounts/report.csv'=>"amount\n100\n"],[],
     ['auth.json'=>$root.'/auth.json','invalid-source.json'=>$root.'/invalid-source.json'],[],[]];
 $failed=false;
 try{tt_backup_build_init($interrupted,'data',$interruptedSources);}catch(RuntimeException){$failed=true;}
 $reservation=tt_backup_build_state($interrupted);
 batch_check($failed&&count($reservation['owned'])===3,'Reserve all staged paths before an interrupted capture');
 batch_check(is_file($reservation['owned'][0])&&is_file($reservation['owned'][1])&&!file_exists($reservation['owned'][2]),'Capture stops at the unsafe source');
 tt_backup_build_cleanup($interrupted,$reservation);
 batch_check(!file_exists($reservation['owned'][0])&&!file_exists($reservation['owned'][1]),'Interrupted capture cleans completed stages');
 $conflict=$root.'/conflict';mkdir($conflict,0700);
 file_put_contents($conflict.'/build-source-1','untracked fixture');
 $failed=false;
 try{tt_backup_build_init($conflict,'data',$interruptedSources);}catch(RuntimeException){$failed=true;}
 tt_backup_build_cleanup($conflict,tt_backup_build_state($conflict));
 batch_check($failed&&file_get_contents($conflict.'/build-source-1')==='untracked fixture','An untracked target is held for review');
 unlink($root.'/invalid-source.json');
 echo "PASS staged path reservations and interrupted capture cleanup\n";

 mkdir($root.'/security-migrations',0700);
 $older='security-migrations/auth-before-master-permissions-20261101T120000Z.json';
 $older2='security-migrations/auth-before-master-permissions-20261101T120100Z.json';
 $other='security-migrations/auth-before-other-change-20261101T120000Z.json';
 $later='security-migrations/auth-before-master-permissions-20261130T120000Z.json';
 file_put_contents($root.'/'.$older,'{"entries":["previous settings"]}');
 file_put_contents($root.'/'.$older2,'{"entries":["previous permissions"]}');
 file_put_contents($root.'/'.$other,'{"entries":["another migration"]}');
 $private=[$older=>$root.'/'.$older,$older2=>$root.'/'.$older2,$other=>$root.'/'.$other,'auth.json'=>$root.'/auth.json'];
 $record=tt_permissions_history_create($password);
 batch_check($record['restoredAndVerified']===2,'History archive includes only recognized rollback filenames');
 batch_check(tt_backup_filter_archived_permissions_history($private)===$private,'No exclusion before independent verification');
 $historyDir=$root.'/backups/.permissions-migration-history';$archive=$historyDir.'/permissions-migration-history.zip';
 copy($archive,$root.'/offsite.zip');mkdir($root.'/historical-recovery',0700);
 tt_permissions_history_restore($root.'/offsite.zip',$password,$root.'/historical-recovery');
 $sha=hash_file('sha256',$root.'/offsite.zip');
 batch_check($sha===$record['sha256']&&file_get_contents($root.'/historical-recovery/'.basename($older))===file_get_contents($root.'/'.$older),'Independent ZIP restores exact original history');
 file_put_contents($historyDir.'/offsite.sha256',str_repeat('0',64));
 batch_check(tt_backup_filter_archived_permissions_history($private)===$private,'Mismatched offsite archive hash keeps history in Data');
 file_put_contents($historyDir.'/offsite.sha256',$sha);
 file_put_contents($root.'/'.$later,'{"entries":["later settings"]}');$private[$later]=$root.'/'.$later;
 batch_check(tt_backup_filter_archived_permissions_history($private)===array_diff_key($private,[$older=>true,$older2=>true]),'Only the verified, unchanged rollbacks are excluded');
 file_put_contents($root.'/'.$older,'{"entries":["changed settings"]}');
 batch_check(tt_backup_filter_archived_permissions_history($private)===array_diff_key($private,[$older2=>true]),'Changed history reenters the backup');
 $changed=tt_backup_build_identity($archive);touch($archive,$changed['mtime']-1);
 batch_check(tt_backup_filter_archived_permissions_history($private)===$private,'Unverified archive replacement restores full daily coverage');
 echo "PASS independently verified history restore and fail-closed backup coverage\n";
}finally{batch_clean($fixture);}
