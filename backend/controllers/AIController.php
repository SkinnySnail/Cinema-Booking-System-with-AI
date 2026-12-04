<?php
require_once __DIR__ . '/../service/ViewingPolicy.php';

class AIController extends BaseController {
    private $db;
    private $data;
    private $client;
    public function __construct() {
        $this->db=Database::getInstance()->getConnection();
        $this->data=new AIData($this->db); $this->client=new AIClient();
    }
    private function viewer(): int {
        // Guest query/form fields must never impersonate an authenticated viewer.
        unset($_REQUEST['auth_user_id'], $_REQUEST['auth_user_role'], $_REQUEST['auth_user_role_id'], $_REQUEST['auth_role_id']);
        $headers = function_exists('getallheaders') ? (getallheaders() ?: []) : [];
        $authHeader = $headers['Authorization']
            ?? $headers['authorization']
            ?? $_SERVER['HTTP_AUTHORIZATION']
            ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
            ?? '';
        if (!empty($authHeader)) AuthMiddleware::authenticate();
        AuthMiddleware::requirePermission('movies.view');
        return (int)($_REQUEST['auth_user_id'] ?? 0);
    }
    public function recommendations() {
        $uid=$this->viewer();
        $hideT18=ViewingPolicy::shouldHideT18ForViewer($this->db);
        $limit=max(1,min(12,(int)($_GET['limit'] ?? 6)));
        $seed=(int)($_GET['movie_id'] ?? 0);
        if ($hideT18 && $seed > 0) {
            $stmt=$this->db->prepare('SELECT age_rating FROM movies WHERE id=? LIMIT 1');
            $stmt->execute([$seed]);
            if (ViewingPolicy::isT18Rating($stmt->fetchColumn())) {
                $seed=0;
            }
        }
        Response::success($this->recommend($uid,$seed,$limit,isset($_GET['cinema_id'])?(int)$_GET['cinema_id']:null,[],[],[],[],$hideT18));
    }
    private function recommend(int $uid,int $seed=0,int $limit=6,?int $cinemaId=null,array $genreIds=[],array $excludedGenreIds=[],array $preferredGenreIds=[],array $allowedAgeRatings=[],bool $excludeT18=false): array {
        $snapshot=$this->data->snapshot($uid,$seed,$limit,$cinemaId);
        $viewerAge = $this->data->profileAge($uid);
        $snapshot['exclude_t18'] = $excludeT18;
        $snapshot['viewer_age'] = $viewerAge;
        if ($excludeT18) {
            $snapshot['movies']=array_values(array_filter(
                $snapshot['movies'],
                fn($m)=>!ViewingPolicy::isT18Rating($m['age_rating'] ?? '')
            ));
            $allowedIds = array_fill_keys(array_map(fn($m) => (int)$m['id'], $snapshot['movies']), true);
            $snapshot['interactions'] = array_values(array_filter(
                $snapshot['interactions'],
                fn($e) => isset($allowedIds[(int)($e['movie_id'] ?? 0)])
            ));
            if ($seed > 0 && !isset($allowedIds[$seed])) {
                $seed = 0;
                $snapshot['movie_id'] = 0;
            }
        }
        if ($allowedAgeRatings) {
            foreach ($snapshot['movies'] as &$movie) {
                $rating = strtoupper(trim((string)($movie['age_rating'] ?? '')));
                $movie['bookable'] = $movie['bookable'] && in_array($rating, $allowedAgeRatings, true);
            }
            unset($movie);
        }
        $preferenceApplied=false;
        if ($genreIds || $excludedGenreIds || $preferredGenreIds) {
            $genreMovies=[];
            $filterIds=array_values(array_unique(array_merge($genreIds,$excludedGenreIds,$preferredGenreIds)));
            $stmt=$this->db->prepare('SELECT movie_id,genre_id FROM movie_genres WHERE genre_id IN ('.implode(',',array_fill(0,count($filterIds),'?')).')');
            $stmt->execute($filterIds);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $genreMovies[(int)$row['movie_id']][]=(int)$row['genre_id'];
            foreach ($snapshot['movies'] as &$movie) {
                $assigned=$genreMovies[(int)$movie['id']] ?? [];
                $movie['bookable']=$movie['bookable'] && (!$genreIds || array_intersect($assigned,$genreIds)) && !array_intersect($assigned,$excludedGenreIds);
            }
            unset($movie);
            if (!$genreIds && $preferredGenreIds) {
                foreach ($snapshot['movies'] as $movie) {
                    if ($movie['bookable'] && (int)$movie['id']!==$seed && array_intersect($genreMovies[(int)$movie['id']] ?? [],$preferredGenreIds)) $preferenceApplied=true;
                }
                if ($preferenceApplied) {
                    foreach ($snapshot['movies'] as &$movie) {
                        $movie['bookable']=$movie['bookable'] && (bool)array_intersect($genreMovies[(int)$movie['id']] ?? [],$preferredGenreIds);
                    }
                    unset($movie);
                }
            }
        }
        try { $result=$this->client->request('/recommendations',$snapshot); $available=true; }
        catch (Exception $e) {
            $available=false; $fallback=array_values(array_filter($snapshot['movies'],fn($m)=>$m['bookable'] && (int)$m['id']!==$seed));
            usort($fallback,fn($a,$b)=>(int)$b['popularity']<=>(int)$a['popularity']);
            $result=['movies'=>array_map(fn($m)=>['id'=>$m['id'],'reason'=>'Phim đang có lịch chiếu'],array_slice($fallback,0,$limit)),
                'concessions'=>[],'mode'=>'popular_fallback'];
        }
        $catalog=array_column($snapshot['movies'],null,'id'); $items=[];
        foreach ($result['movies'] ?? [] as $rank) {
            $movie=$catalog[(int)$rank['id']] ?? null;
            if (!$movie || !$movie['bookable']) continue;
            if ($excludeT18 && ViewingPolicy::isT18Rating($movie['age_rating'] ?? '')) continue;
            $items[]=array_intersect_key($movie,array_flip(['id','title','poster_url','genres','age_rating','duration_minutes','description']))
                + ['reason'=>$rank['reason'] ?? 'Gợi ý cho bạn','score'=>$rank['score'] ?? null];
        }
        $concessions=array_column($snapshot['concessions'],null,'id'); $combos=[];
        foreach ($result['concessions'] ?? [] as $rank) {
            if(isset($concessions[(int)$rank['id']])) $combos[]=$concessions[(int)$rank['id']]+['reason'=>$rank['reason'],'score'=>$rank['score'] ?? null];
        }
        return ['movies'=>$items,'concessions'=>$combos,'mode'=>$result['mode'] ?? 'hybrid','ai_available'=>$available,
            'model'=>$result['model'] ?? $result['mode'] ?? null,'preference_applied'=>$preferenceApplied];
    }

    private function resolveChatMovie(array $parsed,array $context): int {
        return (int)($parsed['movie_id'] ?? (!empty($parsed['reset_movie_context']) ? 0 : ($context['movie_id'] ?? 0)));
    }

    private function coupleShowtimes(array $shows,array $preferredGenreIds,bool $explicitGenre): array {
        if (!$shows) {
            return ['shows'=>[], 'reply'=>'Chưa có suất đúng rạp, ngày và giờ bạn chọn cho buổi hẹn hò. Bạn có thể đổi ngày hoặc rạp.'];
        }
        if ($explicitGenre) {
            return ['shows'=>$shows,'reply'=>'Cho buổi hẹn hò, mình giữ đúng thể loại bạn yêu cầu.'];
        }
        $preferred=array_values(array_filter($shows,fn($show)=>array_intersect(
            array_map('intval',explode(',',(string)($show['genre_ids'] ?? ''))),$preferredGenreIds)));
        if ($preferred) {
            return ['shows'=>$preferred,'reply'=>'Nếu hai bạn muốn một buổi hẹn hò nhẹ nhàng, mình ưu tiên các phim tình cảm hoặc hài đang có suất phù hợp.'];
        }
        return ['shows'=>$shows,'reply'=>'Nếu hai bạn muốn không khí nhẹ nhàng, có thể ưu tiên phim tình cảm hoặc hài. Tuy nhiên, chưa có suất thuộc các thể loại này đúng rạp, ngày và giờ bạn chọn. Các lựa chọn khác còn mở bán ở dưới; hai bạn có thể cân nhắc theo sở thích chung.'];
    }

    private function chatSentiment(string $text): array {
        if ($text === '') {
            return ['reply'=>'Hãy nhập nội dung sau “Phân tích bình luận:” để mình đọc cảm xúc.'];
        }
        try {
            $result = $this->client->request('/sentiment', ['reviews'=>[['id'=>0,'text'=>$text]]]);
        } catch (Exception $e) {
            return ['reply'=>'Hiện chưa thể phân tích cảm xúc. Bạn thử lại sau nhé.', 'ai_available'=>false];
        }
        $item = $result['items'][0];
        $labels = ['positive'=>'tích cực', 'neutral'=>'trung tính', 'negative'=>'tiêu cực'];
        $label = $labels[$item['label']] ?? $item['label'];
        $confidence = number_format((float)$item['confidence'] * 100, 1, ',', '.');
        $reply = "Bình luận có cảm xúc {$label}. Độ tin cậy của model là {$confidence}%.";
        if ($item['needs_review']) $reply .= ' Kết quả có độ tin cậy thấp, bạn nên đọc lại ngữ cảnh.';
        return ['reply'=>$reply, 'model'=>$result['model']];
    }

    private function chatForecast(int $cinemaId, array $shows, string $day, ?string $until=null): array {
        $candidates = [];
        foreach ($shows as $show) {
            $time = new DateTimeImmutable($show['start_time']);
            $candidates[] = ['movie_id'=>(int)$show['movie_id'], 'date'=>$time->format('Y-m-d'),
                'weekday'=>(int)$time->format('N') - 1, 'hour'=>intdiv((int)$time->format('G'), 3) * 3];
        }
        try {
            $result = $this->client->request('/forecast', ['cinema_id'=>$cinemaId,
                'history'=>$this->data->forecastHistory($cinemaId), 'candidates'=>$candidates]);
        } catch (Exception $e) {
            return ['reply'=>'Hiện chưa thể dự báo nhu cầu. Bạn vẫn có thể xem lịch chiếu.', 'ai_available'=>false];
        }
        if (($result['mode'] ?? '') === 'smoothed_prior') {
            return ['reply'=>'Rạp chưa có đủ lịch sử vé để dự báo đáng tin cậy cho các suất này.', 'model'=>'insufficient_history'];
        }
        $ranked = [];
        foreach ($shows as $index => $show) {
            if (!isset($result['items'][$index]['occupancy'])) continue;
            $ranked[] = ['show'=>$show, 'occupancy'=>(float)$result['items'][$index]['occupancy']];
        }
        usort($ranked, fn($a, $b) => ($b['occupancy'] <=> $a['occupancy']) ?: ($a['show']['start_time'] <=> $b['show']['start_time']));
        $links = [];
        foreach (array_slice($ranked, 0, 8) as $row) {
            $show = $row['show'];
            $percent = (int)round($row['occupancy'] * 100);
            $time = date('H:i', strtotime($show['start_time']));
            $dateLabel=$until && $until!==$day ? date('d/m',strtotime($show['start_time'])).' · ' : '';
            $links[] = ['label'=>"{$show['title']} · {$dateLabel}{$time} · dự kiến lấp đầy {$percent}%", 'url'=>'/movie/'.(int)$show['movie_id']];
        }
        $date = date('d/m', strtotime($day));
        if ($until && $until!==$day) $date.=' đến '.date('d/m',strtotime($until));
        return ['reply'=>"Các suất dự kiến đông nhất ngày {$date}. Tỷ lệ lấp đầy là ước tính từ lịch sử vé. Xem sơ đồ ghế để kiểm tra chỗ trống hiện tại.",
            'links'=>$links, 'model'=>$result['mode']];
    }

    private function chatShows(string $day,int $movieId,int $cinemaId,array $parsed,array $genreIds,array $excludedGenreIds,array $preferredGenreIds,int $limit,int $excludedCinemaId=0,array $allowedAgeRatings=[],bool $excludeT18=false): array {
        $sql="SELECT s.id,s.movie_id,s.start_time,m.title,m.age_rating,c.name AS cinema_name,h.name AS hall_name,
            (SELECT GROUP_CONCAT(mg.genre_id) FROM movie_genres mg WHERE mg.movie_id=m.id) AS genre_ids FROM showtimes s
            JOIN movies m ON m.id=s.movie_id JOIN cinema_halls h ON h.id=s.cinema_hall_id JOIN cinemas c ON c.id=h.cinema_id
            WHERE s.start_time>NOW() AND s.start_time>=? AND s.start_time<? AND m.age_rating<>'C' AND m.status<>'Ended' AND LOWER(c.status)='active'";
        $params=[$day.' 00:00:00',(new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d').' 00:00:00'];
        if($excludeT18){$sql.=" AND UPPER(COALESCE(m.age_rating,''))<>'T18'";}
        if($movieId){$sql.=' AND m.id=?';$params[]=$movieId;}
        if($cinemaId){$sql.=' AND c.id=?';$params[]=$cinemaId;}
        if($excludedCinemaId){$sql.=' AND c.id<>?';$params[]=$excludedCinemaId;}
        if($allowedAgeRatings){
            $sql.=' AND UPPER(m.age_rating) IN ('.implode(',',array_fill(0,count($allowedAgeRatings),'?')).')';
            $params=array_merge($params,$allowedAgeRatings);
        }
        foreach ([[$genreIds,false],[$excludedGenreIds,true]] as [$filterIds,$exclude]) {
            if (!$filterIds) continue;
            $sql.=' AND '.($exclude ? 'NOT ' : '').'EXISTS (SELECT 1 FROM movie_genres mg WHERE mg.movie_id=m.id AND mg.genre_id IN ('.implode(',',array_fill(0,count($filterIds),'?')).'))';
            $params=array_merge($params,$filterIds);
        }
        if(isset($parsed['hour'])){$sql.=' AND HOUR(s.start_time)=?';$params[]=(int)$parsed['hour'];}
        elseif(isset($parsed['min_hour'])){$sql.=' AND HOUR(s.start_time)>=?';$params[]=(int)$parsed['min_hour'];}
        if(isset($parsed['max_hour'])){$sql.=' AND HOUR(s.start_time)<?';$params[]=(int)$parsed['max_hour'];}
        $sql.=' ORDER BY ';
        if (in_array($parsed['audience'] ?? null,['couple','kids','family'],true) && !$genreIds && $preferredGenreIds && ($parsed['intent'] ?? '')!=='forecast') {
            $sql.='EXISTS (SELECT 1 FROM movie_genres preferred WHERE preferred.movie_id=m.id AND preferred.genre_id IN ('.implode(',',array_fill(0,count($preferredGenreIds),'?')).')) DESC, ';
            $params=array_merge($params,$preferredGenreIds);
        }
        $sql.='s.start_time,s.id LIMIT '.max(1,min(101,$limit));
        $stmt=$this->db->prepare($sql);$stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function scheduleAlternatives(array $range, int $movieId, int $cinemaId, array $parsed, array $genreIds, array $excludedGenreIds, array $preferredGenreIds, int $limit, array $allowedAgeRatings=[], bool $excludeT18=false): array {
        foreach (ChatSchedulePolicy::nearbyDates($range) as $date) {
            $shows = $this->chatShows($date, $movieId, $cinemaId, $parsed, $genreIds, $excludedGenreIds, $preferredGenreIds, $limit, 0, $allowedAgeRatings, $excludeT18);
            if ($shows) return ['changed' => 'date', 'shows' => $shows];
        }
        if ($cinemaId) {
            $lastDate = new DateTimeImmutable($range['to']);
            for ($day = new DateTimeImmutable($range['from']); $day <= $lastDate; $day = $day->modify('+1 day')) {
                $shows = $this->chatShows($day->format('Y-m-d'), $movieId, 0, $parsed, $genreIds, $excludedGenreIds, $preferredGenreIds, $limit, $cinemaId, $allowedAgeRatings, $excludeT18);
                if ($shows) return ['changed' => 'cinema', 'shows' => $shows];
            }
        }
        return [];
    }

    private function clarification(array $parsed, array $movies, array $cinemas): array {
        $questions = [];
        $movieIds = $parsed['movie_candidates'] ?? [];
        $cinemaIds = $parsed['cinema_candidates'] ?? [];
        if (count($movieIds) > 1) {
            $titles = array_intersect_key(array_column($movies, 'title', 'id'), array_flip($movieIds));
            $questions['movie'] = 'Bạn muốn xem lịch của phim nào trong các phim được nhắc đến? '.implode(', ', array_slice($titles, 0, 4)).'.';
        }
        if (count($cinemaIds) > 1) {
            $names = array_intersect_key(array_column($cinemas, 'name', 'id'), array_flip($cinemaIds));
            $questions['cinema'] = 'Bạn muốn tra lịch ở rạp nào? '.implode(', ', array_slice($names, 0, 4)).'.';
        }
        if (!empty($parsed['ambiguous_date'])) {
            $questions['date'] = !empty($parsed['ambiguous_mai'])
                ? 'Bạn muốn tra lịch phim hay hỏi về ngày mai? Hãy nhập “phim MAI” hoặc “ngày mai”.'
                : 'Bạn muốn xem lịch vào ngày nào? Nếu muốn xem cả khoảng, hãy nhập từ ngày bắt đầu đến ngày kết thúc.';
        }
        return $questions;
    }

    public function chat() {
        $uid=$this->viewer(); $input=self::getRequestData();
        $hideT18=ViewingPolicy::shouldHideT18ForViewer($this->db);
        $message=is_string($input['message'] ?? null) ? trim($input['message']) : '';
        if (!preg_match('/^.{1,1000}$/us', $message)) Response::validationError(['message'=>'Nhập câu hỏi từ 1 đến 1000 ký tự.']);
        $allMovies=$this->data->movies();
        $t18Movies=[];
        if ($hideT18) {
            $movies=[];
            foreach ($allMovies as $m) {
                if (ViewingPolicy::isT18Rating($m['age_rating'] ?? '')) {
                    $t18Movies[]=$m;
                } else {
                    $movies[]=$m;
                }
            }
        } else {
            $movies=$allMovies;
        }
        $cinemas=$this->data->cinemas(); $genres=$this->data->genres();
        $chatSettings=ChatSchedulePolicy::settings((new SystemConfig())->getAll());
        try {
            $parsed=$this->client->request('/chat',['message'=>$message,'movies'=>array_map(fn($m)=>['id'=>(int)$m['id'],'title'=>$m['title']],$movies),
                'cinemas'=>$cinemas,'genres'=>$genres,'today'=>date('Y-m-d'),'schedule_days'=>$chatSettings['ai_chat_schedule_days']]);
        } catch (Exception $e) {
            Response::success(['reply'=>'Trợ lý tạm thời chưa kết nối được. Bạn có thể tra lịch chiếu và đặt vé tại các mục bên dưới.',
                'links'=>[['label'=>'Lịch chiếu','url'=>'/schedule'],['label'=>'Danh sách phim','url'=>'/movies']],'ai_available'=>false]);
        }
        $now = time();
        $context = ChatSchedulePolicy::activeContext(is_array($input['context'] ?? null) ? $input['context'] : [], $chatSettings['ai_chat_context_ttl_minutes'], $now);
        if (!empty($parsed['error'])) Response::success(['reply'=>$parsed['error'].'. Vui lòng nhập lại ngày.','links'=>[],'ai_available'=>true]);
        $movieIds=array_column($movies,'id'); $cinemaIds=array_column($cinemas,'id');
        $movieId=$this->resolveChatMovie($parsed,$context);
        $cinemaId=(int)($parsed['cinema_id'] ?? $context['cinema_id'] ?? 0);
        if(!in_array($movieId,array_map('intval',$movieIds),true)) $movieId=0;
        if(!in_array($cinemaId,array_map('intval',$cinemaIds),true)) $cinemaId=0;
        $range=ChatSchedulePolicy::resolve($parsed,$context,date('Y-m-d'),$chatSettings['ai_chat_schedule_days']);
        $day=$range['from'] ?? date('Y-m-d'); $until=$range['to'] ?? $day;
        $intent=$parsed['intent'] ?? 'unknown'; $links=[]; $reply='';
        $genreCatalog=array_column($genres,null,'id');
        $genreIds=array_values(array_filter(array_unique(array_map('intval',$parsed['genre_ids'] ?? [])),fn($id)=>isset($genreCatalog[$id])));
        $excludedGenreIds=array_values(array_filter(array_unique(array_map('intval',$parsed['excluded_genre_ids'] ?? [])),fn($id)=>isset($genreCatalog[$id])));
        $audience=in_array($parsed['audience'] ?? null,['couple','kids','family'],true) ? $parsed['audience'] : null;
        $couple=$audience==='couple';
        $validRatings=$hideT18 ? ['P','K','T13','T16'] : ['P','K','T13','T16','T18'];
        $rawAllowedRatings=array_values(array_unique(array_filter(
            array_map(fn($r)=>strtoupper(trim((string)$r)), is_array($parsed['allowed_age_ratings'] ?? null) ? $parsed['allowed_age_ratings'] : [])
        )));
        $requestedOnlyT18=$hideT18 && $rawAllowedRatings && count(array_diff($rawAllowedRatings, ['T18'])) === 0;
        if ($hideT18 && !$requestedOnlyT18 && !$movieId && $t18Movies) {
            $normalizedMsg = mb_strtolower($message, 'UTF-8');
            $normalizedMsg = preg_replace('/\s+/u', ' ', trim($normalizedMsg));
            foreach ($t18Movies as $t18Movie) {
                $t18Title = mb_strtolower(trim((string)($t18Movie['title'] ?? '')), 'UTF-8');
                if ($t18Title === '') continue;
                $searchableMsg = $normalizedMsg;
                if ($t18Title === 'mai') {
                    // Tránh nhầm từ chỉ thời gian "ngày mai", "tối mai", "sáng mai"... với tên phim "MAI"
                    $searchableMsg = preg_replace('/\b(?:sáng|trưa|chiều|tối|đêm|ngày)\s+(?:ngày\s+)?mai\b/u', ' ', $searchableMsg);
                }
                if (preg_match('/(?<!\p{L})' . preg_quote($t18Title, '/') . '(?!\p{L})/u', $searchableMsg)) {
                    $requestedOnlyT18 = true;
                    break;
                }
            }
        }
        $allowedAgeRatings=array_values(array_filter(
            $rawAllowedRatings,
            fn($r)=>in_array($r,$validRatings,true)
        ));
        if (!$allowedAgeRatings && in_array($audience,['kids','family'],true)) {
            $allowedAgeRatings=['P','K'];
        }
        $audienceExcludedGenreIds=array_values(array_filter(array_unique(array_map('intval',$parsed['audience_excluded_genre_ids'] ?? [])),fn($id)=>isset($genreCatalog[$id])));
        $effectiveExcludedGenreIds=array_values(array_unique(array_merge($excludedGenreIds,$audienceExcludedGenreIds)));
        $preferredGenreIds=$audience ? array_values(array_filter(array_unique(array_map('intval',$parsed['preferred_genre_ids'] ?? [])),fn($id)=>isset($genreCatalog[$id]) && !in_array($id,$effectiveExcludedGenreIds,true))) : [];
        $genreLabel=implode(', ',array_map(fn($id)=>$genreCatalog[$id]['name'],$genreIds));
        $excludedGenreLabel=implode(', ',array_map(fn($id)=>$genreCatalog[$id]['name'],$excludedGenreIds));
        $ratingLabel=implode('/',$allowedAgeRatings);
        $audienceLabel=$audience==='kids' ? ' phù hợp cho trẻ em (phân loại '.$ratingLabel.')'
            : ($audience==='family' ? ' phù hợp cho gia đình (phân loại '.$ratingLabel.')'
            : ($allowedAgeRatings ? ' (phân loại '.$ratingLabel.')' : ''));
        $preference=$audienceLabel.($genreLabel ? ' thuộc thể loại '.$genreLabel : '').($excludedGenreLabel ? ' (không gồm '.$excludedGenreLabel.')' : '');
        $combined=!empty($parsed['schedule_requested']) && !empty($parsed['recommend_requested']);
        if (($couple || $audience==='kids' || $audience==='family' || $allowedAgeRatings) && !$combined && in_array($intent,['unknown','greeting','showtimes'],true) && empty($parsed['schedule_requested'])) $intent='recommend';
        if ($combined && in_array($intent,['recommend','showtimes','unknown'],true)) $intent='showtimes';
        if (!empty($parsed['range_requested']) && !empty($parsed['schedule_requested']) && in_array($intent,['unknown','greeting','recommend'],true)) $intent='showtimes';
        $model=$parsed['intent_model'] ?? null; $available=true;
        if ($intent==='unknown' && ($movieId || $cinemaId || !empty($parsed['date_explicit']) || isset($parsed['hour']))) $intent='showtimes';
        $scheduleIntent=in_array($intent,['showtimes','booking','forecast'],true);
        $replyContext = ['movie_id'=>$movieId,'cinema_id'=>$cinemaId,'date'=>$day,'date_to'=>$until,'updated_at'=>$now];
        if ($chatSettings['ai_chat_ambiguity_policy'] === 'clarify' && ($scheduleIntent || $intent === 'recommend' || !empty($parsed['ambiguous_mai']))) {
            $questions = $this->clarification($parsed, $movies, $cinemas);
            if ($questions) {
                if (isset($questions['movie']) || !empty($parsed['ambiguous_mai'])) $replyContext['movie_id'] = 0;
                if (isset($questions['cinema'])) $replyContext['cinema_id'] = 0;
                if (isset($questions['date'])) unset($replyContext['date'], $replyContext['date_to']);
                Response::success(['reply'=>implode("\n", $questions),'links'=>[],'intent'=>$intent,'ai_available'=>true,
                    'intent_model'=>$model,'model'=>$model,'clarification_required'=>true,'context'=>$replyContext]);
            }
        }
        if ($scheduleIntent && isset($range['error'])) {
            Response::success(['reply'=>$range['error'],'links'=>[['label'=>'Lịch chiếu','url'=>'/schedule']],
                'intent'=>$intent,'intents'=>[$intent],'ai_available'=>true,'intent_model'=>$model,'model'=>$model,
                'schedule_window'=>$range['window'],'date_range'=>null,'schedule_error'=>'outside_window_or_invalid_range',
                'context'=>array_replace($replyContext,['date'=>$range['window']['from'],'date_to'=>$range['window']['to']])]);
        }
        $groups=[];
        $alternatives=[];
        $showReasons = $chatSettings['ai_chat_show_reasons'] === '1';
        if ($requestedOnlyT18) {
            $reply=ViewingPolicy::T18_RESTRICTED_MESSAGE.' Bạn có thể xem các phim phù hợp với độ tuổi của mình.';
            $links=[['label'=>'Danh sách phim phù hợp','url'=>'/movies'],['label'=>'Xem lịch chiếu','url'=>'/schedule']];
        } elseif ($intent==='sentiment') {
            $result=$this->chatSentiment((string)($parsed['review_text'] ?? ''));
            $reply=$result['reply']; $model=$result['model'] ?? null; $available=$result['ai_available'] ?? true;
        } elseif ($intent==='forecast' && !$cinemaId) {
            $reply='Bạn muốn dự báo ở rạp nào? Ví dụ “Dự báo suất đông tại Galaxy Nguyễn Du tối nay”.';
        } elseif($scheduleIntent) {
            $perDay=$intent==='forecast' ? 100 : $chatSettings['ai_chat_showtimes_per_day'];
            $shows=[];
            for ($cursor=new DateTimeImmutable($day);$cursor<=new DateTimeImmutable($until);$cursor=$cursor->modify('+1 day')) {
                $date=$cursor->format('Y-m-d');
                $rows=$this->chatShows($date,$movieId,$cinemaId,$parsed,$genreIds,$effectiveExcludedGenreIds,$preferredGenreIds,$perDay+1,0,$allowedAgeRatings,$hideT18);
                $more=count($rows)>$perDay;
                $rows=array_slice($rows,0,$perDay);
                if ($couple && $day!==$until && $intent!=='forecast') $rows=$this->coupleShowtimes($rows,$preferredGenreIds,(bool)$genreIds)['shows'];
                $groups[$date]=['shows'=>$rows,'has_more'=>$more];
                $shows=array_merge($shows,$rows);
            }
            if ($intent==='forecast' && $shows) {
                $result=$this->chatForecast($cinemaId, $shows, $day, $until);
                $reply=$result['reply']; $links=$result['links'] ?? [];
                $model=$result['model'] ?? null; $available=$result['ai_available'] ?? true;
            } elseif ($day!==$until) {
                $result=ChatSchedulePolicy::groupedReply($groups,$day,$until,$preference,$perDay,$chatSettings['ai_chat_group_by']);
                $reply=$result['reply']; $links=$result['links'];
                if ($couple && $showReasons) $reply="Nếu muốn buổi hẹn nhẹ nhàng, mình ưu tiên tình cảm/hài khi có suất phù hợp, hoặc giữ thể loại bạn chọn. Các phim khác là lựa chọn thay thế để hai bạn cân nhắc. Chọn ghế cạnh nhau trên sơ đồ ghế; mình chưa kiểm tra ghế trống.\n\n".$reply;
                if($intent==='booking' && !$uid) $reply.=' Vui lòng đăng nhập trước khi chọn ghế và thanh toán.';
            } else {
                $reply=$shows?'Các suất'.$preference.' còn mở bán ngày '.date('d/m',strtotime($day)).':':'Chưa tìm thấy suất'.$preference.' phù hợp ngày '.date('d/m',strtotime($day)).'. Bạn có thể đổi ngày, thể loại, tên phim hoặc rạp.';
                if ($combined && $shows && $showReasons) {
                    $titles=array_values(array_unique(array_column($shows,'title')));
                    $reply='Với yêu cầu của bạn, có thể chọn '.implode(' hoặc ',$titles).$preference.'. Các suất phù hợp ngày '.date('d/m',strtotime($day)).':';
                }
                if ($couple) {
                    $suggestion=$this->coupleShowtimes($shows,$preferredGenreIds,(bool)$genreIds);
                    $shows=$suggestion['shows'];
                    if ($showReasons) {
                        $reply=$suggestion['reply'];
                        if ($shows) $reply.=' Các suất ngày '.date('d/m',strtotime($day)).':';
                        if ($shows) $reply.=' Mở sơ đồ ghế để kiểm tra hai chỗ cạnh nhau.';
                    }
                }
                $groups[$day]['shows'] = $shows;
                if ($shows && $chatSettings['ai_chat_group_by'] === 'date_cinema') {
                    $formatted = ChatSchedulePolicy::groupedReply($groups, $day, $day, $preference, $perDay, 'date_cinema');
                    $reply .= "\n\n".$formatted['reply'];
                    $links = $formatted['links'];
                } else {
                    $movieLinks = [];
                    foreach ($shows as $show) {
                        $key = $show['movie_id'].'/'.$show['cinema_name'];
                        $movieLinks[$key]['title'] = $show['title'].' · '.$show['cinema_name'];
                        $movieLinks[$key]['url'] = '/movie/'.(int)$show['movie_id'];
                        $movieLinks[$key]['slots'][] = date('H:i',strtotime($show['start_time'])).' ('.$show['hall_name'].')';
                    }
                    foreach ($movieLinks as $item) $links[] = ['label'=>$item['title'].' · '.implode(', ', $item['slots']),'url'=>$item['url']];
                    if ($groups[$day]['has_more']) $reply.=' Đang hiển thị tối đa '.$perDay.' suất. Mở Lịch chiếu để xem đầy đủ.';
                }
                if($intent==='booking' && !$uid) $reply.=' Vui lòng đăng nhập trước khi chọn ghế và thanh toán.';
            }
            if (!$shows && $intent !== 'forecast' && $chatSettings['ai_chat_empty_result_policy'] === 'suggest_alternatives') {
                $alternatives = $this->scheduleAlternatives($range, $movieId, $cinemaId, $parsed, $genreIds, $effectiveExcludedGenreIds, $preferredGenreIds, min(3, $perDay), $allowedAgeRatings, $hideT18);
                if ($alternatives) {
                    $reply .= $alternatives['changed'] === 'date' ? "\n\nBạn có thể đổi sang ngày gần nhất có suất phù hợp." : "\n\nBạn có thể xem tại rạp khác trong khoảng ngày đã chọn.";
                    foreach ($alternatives['shows'] as $show) {
                        $label = $show['title'].' · '.$show['cinema_name'].' · '.date('d/m H:i', strtotime($show['start_time'])).' ('.$show['hall_name'].')';
                        $links[] = ['label'=>$label,'url'=>'/movie/'.(int)$show['movie_id']];
                    }
                }
            }
            $links[]=['label'=>'Xem toàn bộ lịch chiếu','url'=>'/schedule'];
        } elseif($intent==='recommend') {
            $recommended=$this->recommend($uid,$movieId,6,$cinemaId ?: null,$genreIds,$effectiveExcludedGenreIds,$preferredGenreIds,$allowedAgeRatings,$hideT18);
            $reply=$recommended['movies'] ? 'Bạn có thể tham khảo các phim'.$preference.' dưới đây. Mở phim để xem suất chiếu và chọn ghế.' : 'Chưa có phim'.$preference.' phù hợp đang mở bán. Bạn có thể xem lại lịch chiếu sau.';
            $model=$recommended['model']; $available=$recommended['ai_available'];
            if ($couple && $showReasons) {
                if (!$recommended['movies']) $reply='Chưa có phim đúng các điều kiện bạn chọn đang mở bán cho buổi hẹn hò.';
                elseif ($genreIds) $reply='Cho buổi hẹn hò, dưới đây là các phim đúng thể loại bạn yêu cầu.';
                elseif ($recommended['preference_applied']) $reply='Nếu hai bạn muốn một buổi hẹn hò nhẹ nhàng, có thể tham khảo các phim tình cảm hoặc hài dưới đây.';
                else $reply='Chưa có phim tình cảm hoặc hài phù hợp đang mở bán. Dưới đây là các lựa chọn khác để hai bạn cân nhắc theo sở thích chung.';
                $reply.=' Mở phim để xem lịch và chọn hai chỗ cạnh nhau trên sơ đồ ghế; mình chưa kiểm tra ghế trống.';
            }
            foreach ($recommended['movies'] as $movie) {
                $reason = 'Có lịch chiếu sắp tới';
                $movieRating = strtoupper(trim((string)($movie['age_rating'] ?? '')));
                if ($audience==='kids') $reason = 'Phù hợp cho trẻ em (nhãn '.$movieRating.')';
                elseif ($audience==='family') $reason = 'Phù hợp cho gia đình (nhãn '.$movieRating.')';
                elseif ($allowedAgeRatings) $reason = 'Phân loại '.$movieRating;
                elseif ($genreLabel) $reason = 'Khớp thể loại bạn chọn';
                elseif ($recommended['preference_applied']) $reason = 'Thuộc nhóm tình cảm hoặc hài';
                $links[] = ['label'=>$movie['title'].($showReasons ? ' — '.$reason : ''),'url'=>'/movie/'.(int)$movie['id']];
            }
        } elseif($intent==='cinemas') {
            $reply='Các rạp đang hoạt động:';
            foreach(array_slice($cinemas,0,8) as $cinema) $reply.="\n".$cinema['name'].' — '.$cinema['address'];
            $links[]=['label'=>'Xem bản đồ rạp','url'=>'/cinemas'];
        } elseif($intent==='concessions') {
            $reply='Bạn có thể chọn bắp, nước hoặc combo khi đặt vé. Giá và tồn kho hiện tại hiển thị tại thực đơn theo rạp.';
            $links[]=['label'=>'Xem thực đơn','url'=>'/concessions'];
        } elseif($intent==='loyalty') {
            $config=new SystemConfig();$rate=(int)$config->get('loyalty_points_rate',10000);
            $reply='Mỗi '.number_format($rate,0,',','.').'đ thanh toán hợp lệ tương ứng 1 điểm. Xem hạng, điểm và voucher trong hồ sơ; điều kiện đổi quà hiển thị trước khi xác nhận.';
            $links=[['label'=>'Điểm và voucher của tôi','url'=>$uid?'/profile':'/login'],['label'=>'Khuyến mãi hiện tại','url'=>'/promotions']];
        } elseif($intent==='payment') {
            $reply='Đặt vé trực tuyến hỗ trợ VNPay và thẻ Visa. Tại quầy có thể thanh toán tiền mặt hoặc VNPay. Chỉ xác nhận thanh toán trên trang thanh toán chính thức; trợ lý không thu tiền hoặc xin mã OTP.';
            $links[]=['label'=>'Kiểm tra đơn của tôi','url'=>$uid?'/bookings':'/login'];
        } elseif($intent==='cancel') {
            $reply='Mở Lịch sử đặt vé để xem trạng thái và thao tác được phép với từng đơn. Việc hủy hoặc hoàn vé phải được xác nhận tại màn hình tương ứng; trợ lý chưa thay đổi đơn của bạn.';
            $links[]=['label'=>'Lịch sử đặt vé','url'=>$uid?'/bookings':'/login'];
        } else {
            $reply='Chào bạn! Mình hỗ trợ gợi ý phim, tìm lịch theo tên phim/rạp/ngày, hướng dẫn đặt vé, bắp nước và điểm thưởng. Thử: “Lịch chiếu ngày mai” hoặc “Tôi nên xem phim gì?”.';
        }
        if ($scheduleIntent && !empty($range['note'])) $reply=$range['note']."\n".$reply;
        $historyId = null;
        if ($uid > 0 && $available) {
            try {
                $historyId = (new AIChatHistory($this->db))->saveTurn(
                    $uid,
                    $message,
                    $reply,
                    $intent,
                    is_string($model) ? $model : null,
                    $links,
                    (int)$chatSettings['ai_chat_history_retention_days']
                );
            } catch (Throwable $e) {
                error_log('AI chat history save failed: ' . $e->getMessage());
            }
        }
        Response::success(['reply'=>$reply,'links'=>$links,'intent'=>$intent,'ai_available'=>$available,
            'history_id'=>$historyId,
            'intents'=>$combined && $intent==='showtimes' ? ['showtimes','recommend'] : [$intent],
            'genres'=>array_map(fn($id)=>$genreCatalog[$id]['name'],$genreIds),
            'excluded_genres'=>array_map(fn($id)=>$genreCatalog[$id]['name'],$excludedGenreIds),
            'audience_excluded_genres'=>array_map(fn($id)=>$genreCatalog[$id]['name'],$audienceExcludedGenreIds),
            'audience'=>$audience,
            'allowed_age_ratings'=>$allowedAgeRatings,
            'intent_model'=>$parsed['intent_model'] ?? null,'model'=>$model,
            'schedule_window'=>$range['window'],
            'date_range'=>$scheduleIntent ? ['from'=>$day,'to'=>$until,'clipped'=>$range['clipped']] : null,
            'schedule'=>$scheduleIntent && $intent!=='forecast' ? $groups : null,
            'alternatives'=>$alternatives ?: null,
            'context'=>$replyContext]);
    }
    private function requireSignedInViewer(): int {
        unset($_REQUEST['auth_user_id'], $_REQUEST['auth_user_role'], $_REQUEST['auth_user_role_id'], $_REQUEST['auth_role_id']);
        AuthMiddleware::authenticate();
        $uid = (int)($_REQUEST['auth_user_id'] ?? 0);
        if ($uid <= 0) {
            Response::unauthorized('Vui lòng đăng nhập để sử dụng lịch sử chat.');
        }
        return $uid;
    }

    public function chatHistory() {
        $uid = $this->requireSignedInViewer();
        $limit = max(1, min(100, (int)($_GET['limit'] ?? 30)));
        $page = max(1, (int)($_GET['page'] ?? 1));
        $settings = ChatSchedulePolicy::settings((new SystemConfig())->getAll());
        $retentionDays = (int)$settings['ai_chat_history_retention_days'];
        $result = (new AIChatHistory($this->db))->listByUser($uid, $limit, $page);
        Response::success([
            'items' => $result['items'],
            'retention_days' => $retentionDays,
            'pagination' => [
                'page' => $result['page'],
                'limit' => $result['limit'],
                'total' => $result['total'],
                'total_pages' => (int)ceil($result['total'] / max(1, $result['limit'])),
            ],
        ]);
    }

    public function clearChatHistory() {
        $uid = $this->requireSignedInViewer();
        $deleted = (new AIChatHistory($this->db))->deleteAllByUser($uid);
        Response::success(['deleted' => $deleted], 'Đã xóa toàn bộ lịch sử chat của bạn.');
    }

    public function deleteChatHistoryItem($id) {
        $uid = $this->requireSignedInViewer();
        $messageId = (int)$id;
        if ($messageId <= 0) {
            Response::validationError(['id' => 'ID lịch sử chat không hợp lệ.']);
        }
        $deleted = (new AIChatHistory($this->db))->deleteOne($uid, $messageId);
        if (!$deleted) {
            Response::notFound('Không tìm thấy mục lịch sử chat này.');
        }
        Response::success(['deleted' => true, 'id' => $messageId], 'Đã xóa mục lịch sử chat.');
    }

    public function sentiments() {
        AuthMiddleware::requireManager(); AuthMiddleware::requirePermission('reviews.view_all');
        $input=self::getRequestData();
        if (!is_array($input['review_ids'] ?? null)) Response::validationError(['review_ids'=>'Danh sách đánh giá không hợp lệ.']);
        $ids=array_values(array_unique(array_filter(array_map('intval',$input['review_ids']),fn($id)=>$id>0)));
        if(!$ids || count($ids)>100) Response::validationError(['review_ids'=>'Chọn từ 1 đến 100 đánh giá.']);
        $params=$ids;$sql='SELECT r.id,r.comment AS text FROM reviews r WHERE r.id IN ('.implode(',',array_fill(0,count($ids),'?')).')';
        $isAdmin=(int)($_REQUEST['auth_user_role_id'] ?? 0)===5 || ($_REQUEST['auth_user_role'] ?? '')==='Admin';
        if(!$isAdmin){
            $sql.=' AND EXISTS(SELECT 1 FROM showtimes s JOIN cinema_halls h ON h.id=s.cinema_hall_id JOIN cinemas c ON c.id=h.cinema_id WHERE s.movie_id=r.movie_id AND (c.manager_id=? OR EXISTS(SELECT 1 FROM cinema_staff cs WHERE cs.cinema_id=c.id AND cs.user_id=?)))';
            $params[]=(int)$_REQUEST['auth_user_id'];$params[]=(int)$_REQUEST['auth_user_id'];
        }
        $stmt=$this->db->prepare($sql);$stmt->execute($params);$reviews=$stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach($reviews as &$review) {
            preg_match('/^.{0,5000}/us',(string)$review['text'],$match);
            $review['text']=$match[0] ?? '';
        }
        unset($review);
        try { Response::success($this->client->request('/sentiment',['reviews'=>$reviews])); }
        catch(Exception $e){Response::error('Chưa kết nối được dịch vụ phân tích cảm xúc. Vui lòng thử lại.',503);}
    }
}
