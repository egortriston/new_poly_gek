<?php
declare(strict_types=1);
const CHAIR_FIELDS=[
    'university'=>'education_university','education'=>'education_name','qualification'=>'education_speciality',
    'specialization'=>'education_specialization',
    'educationDiplomaSeries'=>'education_diploma_series','educationDiplomaNumber'=>'education_diploma_number','educationDiplomaDate'=>'education_diploma_date',
    'diplomaSeries'=>'diploma_series','diplomaNumber'=>'diploma_nu','diplomaDate'=>'diploma_date',
    'department'=>'by_department','speciality'=>'by_speciality','certificateSeries'=>'at_series',
    'certificateNumber'=>'at_nu','certificateDate'=>'at_date','honoraryTitle'=>'honorary_title',
    'publications'=>'publications','lectures'=>'lectures','type_activity'=>'type_activity','career_activity'=>'career_activity','candidate_is'=>'candidate_is',
];
function personFromMember(array $row): array
{
    return ['id'=>'member:'.$row['sm_id'],'version'=>version($row),'name'=>$row['sm_name']??'','organization'=>$row['organization']??'',
        'inn'=>$row['organization_inn']??'','gender'=>isset($row['gender'])?($row['gender']==='t'?'female':'male'):'',
        'birthDate'=>$row['birth_date']??'','email'=>$row['email']??'','phone'=>$row['phone']??'','academicTitle'=>$row['academic_title']??'',
        'position'=>$row['sm_position']??'','degree'=>$row['academic_degree']??'','rank'=>$row['academic_rank']??'',
        'kind'=>$row['sm_outer']==='t'?'external':'internal','color'=>'sage','initials'=>mb_substr($row['sm_name']??'',0,1)];
}
function chairState(array $row): array
{
    $schools=rows('SELECT id_school FROM sec_chair_school WHERE id_predsedatel_sc=$1 ORDER BY id_school',[$row['id_predsedatel_sc']]);
    $programs=rows('SELECT p.id_mep::text AS id_mep, p.id_direction::text AS id_direction FROM sec_program s JOIN program_list p ON p.id_program=s.id_program WHERE s.id_predsedatel_sc=$1 ORDER BY p.id_program,p.id_mep',[$row['id_predsedatel_sc']]);
    return ['record'=>$row,'schools'=>array_column($schools,'id_school'),'programs'=>array_column($programs,'id_mep'),'directions'=>array_values(array_unique(array_column($programs,'id_direction')))];
}
function chairDiplomaValues(array $row): array
{
    $result=[];
    foreach(['educationDiploma'=>['education_diploma_series','education_diploma_number'],
        'degreeDiploma'=>['diploma_series','diploma_nu'],
        'certificate'=>['at_series','at_nu']] as $key=>[$series,$number])
        $result[$key]=trim(implode(' ',array_filter([$row[$series]??'', $row[$number]??''],fn($value)=>trim((string)$value)!=='')));
    return $result;
}
function peopleSnapshot(): array
{
    $members=rows('SELECT * FROM sec_member ORDER BY sm_name, sm_id');
    $people=array_map('personFromMember',$members);$external=[];$chairmen=[];$complex=[];
    foreach($members as $member)if($member['sm_outer']==='t')$external[]=['id'=>(string)$member['sm_id'],'personId'=>'member:'.$member['sm_id'],'sphere'=>'Бизнес','schoolIds'=>[],'values'=>[],'version'=>version($member)];
    foreach(rows('SELECT t.*, s.name_school FROM teacher t LEFT JOIN school s ON s.id_school=t.id_school ORDER BY t.name_teacher') as $teacher){
        if(array_filter($members,fn($m)=>$m['employee_number']!==null&&$m['employee_number']===$teacher['id_teacher']))continue;
        $people[]=['id'=>'teacher:'.$teacher['id_teacher'],'name'=>$teacher['name_teacher']??'','organization'=>$teacher['name_school']??'', 'position'=>$teacher['position_teacher']??'','degree'=>$teacher['academic_degree']??'','rank'=>$teacher['academic_rank']??'','kind'=>'internal','color'=>'sage','initials'=>mb_substr($teacher['name_teacher']??'',0,1)];
    }
    foreach(rows("SELECT * FROM sec_predsedatel_s WHERE area IS NOT NULL AND btrim(area)<>'' ORDER BY id_predsedatel_sc") as $row){
        if(!array_filter($people,fn($person)=>$person['id']==='member:'.$row['sm_id'])){
            $people[]=['id'=>'member:'.$row['sm_id'],'name'=>'Участник не найден','organization'=>'Нарушена связь в исходных данных','position'=>'','degree'=>'','rank'=>'','kind'=>'external','color'=>'sage','initials'=>'?','missing'=>true];
        }
        $state=chairState($row);$values=[];foreach(CHAIR_FIELDS as $key=>$column)$values[$key]=$row[$column]??'';
        $values=array_merge($values,chairDiplomaValues($row));
        $member=rows('SELECT academic_degree,academic_rank,academic_title FROM sec_member WHERE sm_id=$1',[$row['sm_id']])[0]??[];
        foreach(['academicDegree'=>'academic_degree','academicRank'=>'academic_rank','academicTitle'=>'academic_title'] as $key=>$column)$values[$key]=$member[$column]??'';
        $entry=['id'=>(string)$row['id_predsedatel_sc'],'personId'=>'member:'.$row['sm_id'],'sphere'=>$row['area']??'','schoolIds'=>$state['schools'],'programIds'=>$state['programs'],'directionIds'=>$state['directions'],'values'=>$values,'version'=>version($state)];
        if($row['complex']==='t')$complex[]=$entry;else $chairmen[]=$entry;
    }
    return ['people'=>$people,'entries'=>['external'=>$external,'chairmen'=>$chairmen,'complex'=>$complex]];
}
function memberId(string $key): string
{
    if(str_starts_with($key,'member:')){$id=substr($key,7);lockedRecord('sec_member','sm_id',$id);return $id;}
    if(!str_starts_with($key,'teacher:'))throw new ApiError(422,'INVALID_PERSON','Выберите человека из справочника.');
    $id=substr($key,8);$teacher=lockedRecord('teacher','id_teacher',$id);
    $existing=rows('SELECT sm_id FROM sec_member WHERE employee_number=$1',[$id]);
    if(count($existing)>1)throw new ApiError(409,'AMBIGUOUS_PERSON','Для преподавателя найдено несколько записей участников. Обратитесь к администратору.');
    if($existing)return (string)$existing[0]['sm_id'];
    $school=rows('SELECT name_school FROM school WHERE id_school=$1',[$teacher['id_school']]);
    return insertRecord('sec_member',['employee_number'=>$id,'sm_name'=>$teacher['name_teacher'],'sm_outer'=>'f','academic_degree'=>$teacher['academic_degree'],'academic_rank'=>$teacher['academic_rank'],'organization'=>$school[0]['name_school']??null,'sm_position'=>$teacher['position_teacher']],'sm_id');
}
function savePeople(string $category,array $body): array
{
    if(!in_array($category,['external','member','chairmen','complex'],true))throw new ApiError(404,'NOT_FOUND','Таблица не найдена.');
    return transaction(function()use($category,$body){
        $id=requiredText($body,'id');
        if($category==='external'||$category==='member'){
            $old=$id?lockedRecord('sec_member','sm_id',$id):null;
            if($category==='member'&&!$old)throw new ApiError(422,'VALIDATION','Выберите существующего участника.');
            if($old){if($category==='external'&&$old['sm_outer']!=='t')throw new ApiError(409,'INVALID_PERSON','Это внутренний участник.');requireVersion($body,$old);}
            $person=$body['person']??[];if(!is_array($person))throw new ApiError(422,'VALIDATION','Неверные сведения участника.');
            $values=['sm_outer'=>$old?$old['sm_outer']:'t'];foreach(['name'=>'sm_name','organization'=>'organization','position'=>'sm_position','email'=>'email'] as $key=>$column)$values[$column]=requiredText($person,$key,$key==='name');
            $inn=requiredText($person,'inn')?:null;
            if($category==='external'){
                foreach(['degree'=>'academic_degree','rank'=>'academic_rank'] as $key=>$column){
                    if(array_key_exists($key,$person))$values[$column]=trim(requiredText($person,$key)??'');
                }
            }
            if($inn!==null&&!preg_match('/^\d{10}(?:\d{2})?$/D',$inn))throw new ApiError(422,'VALIDATION','ИНН должен содержать 10 или 12 цифр.');
            $values['organization_inn']=$inn;
            $phone=requiredText($person,'phone')?:null;
            if($phone!==null&&!preg_match('/^\+7\d{10}$/D',$phone))throw new ApiError(422,'VALIDATION','Телефон укажите в формате +7XXXXXXXXXX.');
            $values['phone']=$phone;
            $gender=requiredText($person,'gender')?:null;
            if(!in_array($gender,[null,'male','female'],true))throw new ApiError(422,'VALIDATION','Выберите пол из списка.');
            $values['gender']=$gender===null?null:($gender==='female'?'t':'f');
            $birth=requiredText($person,'birthDate')?:null;
            if($birth!==null&&(!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$birth)||!checkdate((int)substr($birth,5,2),(int)substr($birth,8,2),(int)substr($birth,0,4))))throw new ApiError(422,'VALIDATION','Проверьте дату рождения.');
            $values['birth_date']=$birth;
            if($id)updateRecord('sec_member','sm_id',$id,$values);else $id=insertRecord('sec_member',$values,'sm_id');
            return ['id'=>$id];
        }
        $requiredColumns=['education_diploma_series','education_diploma_number','education_diploma_date','education_specialization'];
        $present=rows("SELECT column_name FROM information_schema.columns WHERE table_schema='public' AND table_name='sec_predsedatel_s' AND column_name=ANY($1::text[])",['{'.implode(',',$requiredColumns).'}']);
        if(count($present)!==count($requiredColumns))throw new ApiError(503,'DATABASE_MIGRATION_REQUIRED','Структура выбранной базы не обновлена для карточек председателей. Обратитесь к администратору.');
        $old=$id?lockedRecord('sec_predsedatel_s','id_predsedatel_sc',$id):null;
        $reactivated=false;
        if($old){if(($old['complex']==='t')!==($category==='complex'))throw new ApiError(409,'WRONG_CATEGORY','Неверный тип карточки.');requireVersion($body,chairState($old));}
        $sphere=requiredText($body,'sphere',true);
        if(!in_array($sphere,['Образование','Бизнес'],true))throw new ApiError(422,'VALIDATION','Выберите сферу деятельности.');
        $schools=$body['schoolIds']??null;
        if(!is_array($schools)||count($schools)>100||count($schools)!==count(array_unique($schools)))throw new ApiError(422,'VALIDATION','Некорректный список школ.');
        if(!$schools)throw new ApiError(422,'VALIDATION','Выберите хотя бы одну высшую школу.');
        if($category==='chairmen'&&count($schools)!==1)throw new ApiError(422,'VALIDATION','Выберите одну высшую школу.');
        foreach($schools as $school){if(!is_string($school))throw new ApiError(422,'VALIDATION','Неверная школа.');referenceExists('school','id_school',$school);}
        $smId=$old?(string)$old['sm_id']:memberId(requiredText($body,'personId',true));
        if(!$old){
            $inactive=rows("SELECT * FROM sec_predsedatel_s WHERE sm_id=$1 AND (area IS NULL OR btrim(area)='') FOR UPDATE",[$smId]);
            if(count($inactive)>1)throw new ApiError(409,'AMBIGUOUS_PERSON','Для председателя найдено несколько снятых карточек. Обратитесь к администратору.');
            if($inactive){$old=$inactive[0];$id=(string)$old['id_predsedatel_sc'];$reactivated=true;}
        }
        if($old && !pg_num_rows(query('SELECT 1 FROM sec_member WHERE sm_id=$1',[$smId])))
            throw new ApiError(409,'MISSING_PERSON','Связанный участник отсутствует. Сначала нужно уточнить и восстановить связь карточки.');
        // The legacy system allows one professional card per member across both kinds.
        if(!$old && pg_num_rows(query("SELECT 1 FROM sec_predsedatel_s WHERE sm_id=$1 AND area IS NOT NULL AND btrim(area)<>''",[$smId])))throw new ApiError(409,'DUPLICATE','Карточка этого председателя уже существует.');
        $values=['sm_id'=>$smId,'area'=>$sphere,'complex'=>$category==='complex'?'t':'f'];
        $fields=$body['values']??[];if(!is_array($fields))throw new ApiError(422,'VALIDATION','Неверные поля карточки.');
        $memberFields=[];
        foreach(['academicDegree'=>'academic_degree','academicRank'=>'academic_rank','academicTitle'=>'academic_title'] as $key=>$column)
            if(array_key_exists($key,$fields))$memberFields[$column]=requiredText($fields,$key);
        $person=$body['person']??null;
        if($person!==null){
            if(!is_array($person))throw new ApiError(422,'VALIDATION','Неверные сведения участника.');
            foreach(['organization'=>'organization','position'=>'sm_position','email'=>'email'] as $key=>$column)
                if(array_key_exists($key,$person))$memberFields[$column]=requiredText($person,$key);
            if(array_key_exists('inn',$person)){
                $inn=requiredText($person,'inn')?:null;
                if($inn!==null&&!preg_match('/^\d{10}(?:\d{2})?$/D',$inn))throw new ApiError(422,'VALIDATION','ИНН должен содержать 10 или 12 цифр.');
                $memberFields['organization_inn']=$inn;
            }
            if(array_key_exists('phone',$person)){
                $phone=requiredText($person,'phone')?:null;
                if($phone!==null&&!preg_match('/^\+7\d{10}$/D',$phone))throw new ApiError(422,'VALIDATION','Телефон укажите в формате +7XXXXXXXXXX.');
                $memberFields['phone']=$phone;
            }
            if(array_key_exists('gender',$person)){
                $gender=requiredText($person,'gender')?:null;
                if(!in_array($gender,[null,'male','female'],true))throw new ApiError(422,'VALIDATION','Выберите пол из списка.');
                $memberFields['gender']=$gender===null?null:($gender==='female'?'t':'f');
            }
            if(array_key_exists('birthDate',$person)){
                $birth=requiredText($person,'birthDate')?:null;
                if($birth!==null&&(!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$birth)||!checkdate((int)substr($birth,5,2),(int)substr($birth,8,2),(int)substr($birth,0,4))))throw new ApiError(422,'VALIDATION','Проверьте дату рождения.');
                $memberFields['birth_date']=$birth;
            }
        }
        if($memberFields){
            $member=lockedRecord('sec_member','sm_id',$smId);
            $changed=array_filter($memberFields,fn($value,$column)=>(string)($value??'')!==(string)($member[$column]??''),ARRAY_FILTER_USE_BOTH);
            if($changed){
                requireVersion(['version'=>$body['person']['version']??null],$member);
                updateRecord('sec_member','sm_id',$smId,$changed);
            }
        }
        $programs=$body['programIds']??($reactivated?chairState($old)['programs']:[]);
        if(!is_array($programs)||count($programs)>300||count($programs)!==count(array_unique($programs)))throw new ApiError(422,'VALIDATION','Некорректный список образовательных программ.');
        $directions=[];
        $programCodes=[];
        foreach($programs as $program){
            if(!is_string($program))throw new ApiError(422,'VALIDATION','Неверная образовательная программа.');
            $programRow=rows('SELECT id_program,id_direction FROM program_list WHERE id_mep=$1',[$program])[0]??throw new ApiError(422,'INVALID_REFERENCE','Образовательная программа не найдена.');
            $directions[]=(string)$programRow['id_direction'];
            $programCodes[]=(string)$programRow['id_program'];
        }
        foreach(CHAIR_FIELDS as $key=>$column){if(array_key_exists($key,$fields)){
            $value=requiredText($fields,$key);
            if(in_array($column,['education_diploma_date','diploma_date','at_date'],true)&&$value!==null&&$value!==''&&$value!==($old[$column]??null)
                &&(!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$value)||!checkdate((int)substr($value,5,2),(int)substr($value,8,2),(int)substr($value,0,4))))
                throw new ApiError(422,'VALIDATION','Дату укажите в формате ДД.ММ.ГГГГ.');
            if($column==='education_speciality'&&$value!==null&&$value!==($old[$column]??null))$value=preg_replace('/^\s*квалификация\s*[—:-]\s*/iu','',trim($value));
            if($column==='education_specialization'&&$value!==null&&$value!==($old[$column]??null))$value=preg_replace('/^\s*специализация\s*[—:-]\s*/iu','',trim($value));
            $values[$column]=$column==='education_diploma_date'&&$value===''?null:$value;
        }}
        foreach(['educationDiploma'=>['education_diploma_series','education_diploma_number'],
            'degreeDiploma'=>['diploma_series','diploma_nu'],
            'certificate'=>['at_series','at_nu']] as $key=>[$series,$number]){
            if(!array_key_exists($key,$fields))continue;
            $combined=requiredText($fields,$key)??'';
            if($combined===(string)(chairDiplomaValues($old??[])[$key]))continue;
            $values[$series]='';
            $values[$number]=$combined;
        }
        if($old)updateRecord('sec_predsedatel_s','id_predsedatel_sc',$id,$values);else $id=insertRecord('sec_predsedatel_s',$values,'id_predsedatel_sc');
        query('DELETE FROM sec_program WHERE id_predsedatel_sc=$1',[$id]);
        foreach($programCodes as $programCode)query('INSERT INTO sec_program(id_predsedatel_sc,id_program) VALUES($1,$2)',[$id,$programCode]);
        query('DELETE FROM sec_chair_school WHERE id_predsedatel_sc=$1',[$id]);
        foreach($schools as $school)query('INSERT INTO sec_chair_school(id_predsedatel_sc,id_school) VALUES($1,$2)',[$id,$school]);
        $result=['id'=>$id];
        if((!$old||$reactivated) && isset($body['academicYear'])){
            $member=rows('SELECT sm_name FROM sec_member WHERE sm_id=$1',[$smId])[0];
            $result['archiveFolder']=archiveEnsureChairman($smId,requiredText($body,'academicYear',true),(string)$member['sm_name']);
        }
        return $result;
    });
}

function chairmanArchiveFolder(string $category,array $body): array
{
    if(!in_array($category,['chairmen','complex'],true))throw new ApiError(404,'NOT_FOUND','Таблица не найдена.');
    return transaction(function()use($category,$body){
        $id=requiredText($body,'id',true);
        $row=lockedRecord('sec_predsedatel_s','id_predsedatel_sc',$id);
        if(($row['complex']==='t')!==($category==='complex'))throw new ApiError(409,'WRONG_CATEGORY','Неверный тип карточки.');
        requireVersion($body,chairState($row));
        $member=rows('SELECT sm_name FROM sec_member WHERE sm_id=$1',[$row['sm_id']])[0]??null;
        if(!$member)throw new ApiError(409,'MISSING_PERSON','Связанный участник отсутствует. Сначала нужно уточнить и восстановить связь карточки.');
        return ['folder'=>archiveEnsureChairman((string)$row['sm_id'],requiredText($body,'academicYear',true),(string)$member['sm_name'])];
    });
}
function deletePeople(string $category,array $body): array
{
    return transaction(function()use($category,$body){
        $id=requiredText($body,'id',true);
        if($category==='external'){
            $row=lockedRecord('sec_member','sm_id',$id);requireVersion($body,$row);
            if($row['sm_outer']!=='t')throw new ApiError(409,'INVALID_PERSON','Это внутренний участник.');
            $cardIds=array_column(rows('SELECT id_predsedatel_sc FROM sec_predsedatel_s WHERE sm_id=$1 FOR UPDATE',[$id]),'id_predsedatel_sc');
            foreach($cardIds as $cardId){
                query('DELETE FROM sec_program WHERE id_predsedatel_sc=$1',[$cardId]);
                query('DELETE FROM sec_chair_school WHERE id_predsedatel_sc=$1',[$cardId]);
            }
            query('DELETE FROM sec_predsedatel_s WHERE sm_id=$1',[$id]);
            query('DELETE FROM sec_sm WHERE sm_id=$1',[$id]);
            query('UPDATE sec SET chairman=NULL WHERE chairman=$1',[$id]);
            query('DELETE FROM sec_member WHERE sm_id=$1',[$id]);
        }else{
            if(!in_array($category,['chairmen','complex'],true))throw new ApiError(404,'NOT_FOUND','Таблица не найдена.');
            $row=lockedRecord('sec_predsedatel_s','id_predsedatel_sc',$id);requireVersion($body,chairState($row));
            if(($row['complex']==='t')!==($category==='complex'))throw new ApiError(409,'WRONG_CATEGORY','Неверный тип карточки.');
            query('DELETE FROM sec_chair_school WHERE id_predsedatel_sc=$1',[$id]);
            query('UPDATE sec_predsedatel_s SET area=NULL WHERE id_predsedatel_sc=$1',[$id]);
        }
        return ['deleted'=>true,'deactivated'=>$category!=='external'];
    });
}
