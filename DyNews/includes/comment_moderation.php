<?php
// includes/comment_moderation.php

/**
 * Chuẩn hóa chuỗi Unicode, loại bỏ ký tự ẩn (zero-width) và chuyển về chữ thường.
 */
function normalizeModerationText(string $text): string
{
    // Xóa ký tự ẩn dùng để lách bộ lọc
    $text = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}\x{00AD}\x{2060}]/u', '', $text) ?? $text;

    if (class_exists('Normalizer')) {
        $norm = Normalizer::normalize($text, Normalizer::FORM_KC);
        if (is_string($norm)) {
            $text = $norm;
        }
    }

    $text = mb_strtolower($text, 'UTF-8');
    $text = preg_replace('/[\s_]+/u', ' ', $text) ?? $text;

    return trim($text);
}

/**
 * Tạo các biến thể chuẩn hóa để bắt cả leetspeak và ký tự chèn giữa chữ.
 *
 * @return array{base: string, deobfuscated: string, leetspeak: string}
 */
function buildModerationVariants(string $normalized): array
{
    // Bỏ dấu chấm/sao/gạch giữa chữ (vd: f.u.c.k -> fuck, đ*m -> đm)
    $deobfuscated = preg_replace('/(?<=[\p{L}\p{N}])[.*\-_~|\\/\'`]+(?=[\p{L}\p{N}])/u', '', $normalized) ?? $normalized;

    // Quy đổi ký tự leetspeak phổ biến trong token có chứa chữ hoặc ký hiệu
    $leetspeak = preg_replace_callback('/\S+/u', static function (array $m): string {
        $token = $m[0];
        if (!preg_match('/[\p{L}@$!*]/u', $token)) {
            return $token;
        }
        $mapped = strtr($token, [
            '0' => 'o',
            '1' => 'i',
            '!' => 'i',
            '3' => 'e',
            '4' => 'a',
            '@' => 'a',
            '5' => 's',
            '$' => 's',
            '7' => 't',
            '+' => 't',
            '*' => '',
        ]);
        return preg_replace('/(?<=[\p{L}])[.\-_~|\\/]+(?=[\p{L}])/u', '', $mapped) ?? $mapped;
    }, $deobfuscated) ?? $deobfuscated;

    return [
        'base'         => $normalized,
        'deobfuscated' => $deobfuscated,
        'leetspeak'    => $leetspeak,
    ];
}

/**
 * Kiểm tra nội dung bình luận có chứa ngôn từ nhạy cảm / phản cảm ở mọi ngôn ngữ hay không.
 *
 * @return array{is_sensitive: bool, matched: array<int, string>}
 */
function checkSensitiveComment(string $content): array
{
    $normalized = normalizeModerationText($content);
    if ($normalized === '') {
        return ['is_sensitive' => false, 'matched' => []];
    }

    $variants = buildModerationVariants($normalized);
    $targets = array_values(array_unique([
        $variants['base'],
        $variants['deobfuscated'],
        $variants['leetspeak'],
    ]));

    // 1. Từ/cụm từ dùng ranh giới chữ Unicode (Tiếng Việt, Anh, Pháp, Đức, Tây Ban Nha, Bồ Đào Nha, Nga, Ý, Ba Lan, Thổ Nhĩ Kỳ, Indo/Malay, Hindi Latin...)
    $boundaryWords = [
        // Tiếng Việt (có dấu, không dấu, viết tắt, lách luật)
        'địt', 'dit', 'đụ', 'lồn', 'cặc', 'buồi', 'dái', 'cứt', 'ỉa', 'đái',
        'đéo', 'deo', 'đếch', 'đm', 'dm', 'đcm', 'dcm', 'đkm', 'dkm', 'đmm', 'dmm',
        'vcl', 'vkl', 'vl', 'clm', 'clmm', 'cmm', 'cc', 'ml', 'sml', 'đb',
        'đĩ', 'điếm', 'phò', 'cave', 'súc vật', 'suc vat', 'súc sinh', 'suc sinh',
        'chó chết', 'cho chet', 'óc chó', 'oc cho', 'ngu học', 'ngu ngốc', 'thằng ngu', 'con ngu',
        'đồ ngu', 'do ngu', 'con điên', 'thằng điên', 'khốn nạn', 'khon nan', 'mất dạy', 'mat day',
        'vô học', 'vo hoc', 'rác rưởi', 'rac ruoi', 'cút đi', 'biến mẹ', 'mẹ mày', 'me may',
        'cha mày', 'bố mày', 'bo may', 'cả lò', 'tổ sư', 'con mẹ', 'thằng chó', 'con chó',
        'vãi lồn', 'vai lon', 'vãi cặc', 'vãi đái', 'hãm lồn', 'ngu lồn', 'mặt lồn',
        'bú cu', 'bu cu', 'chết mẹ', 'chet me', 'đập chết', 'giết chết', 'loz', 'lon', 'cac', 'buoi',
        'cmm', 'đĩ điếm', 'thú vật', 'đồ chó', 'sủa', 'ngu vãi', 'hãm vãi',

        // Tiếng Anh (English)
        'fuck', 'fucking', 'fucker', 'motherfucker', 'fck', 'stfu', 'wtf',
        'shit', 'bullshit', 'shitty', 'bitch', 'bitches', 'asshole', 'bastard',
        'dick', 'dickhead', 'cock', 'pussy', 'cunt', 'slut', 'whore', 'skank',
        'retard', 'retarded', 'nigger', 'nigga', 'faggot', 'fag', 'dyke',
        'wanker', 'twat', 'jackass', 'dumbass', 'dipshit', 'scumbag', 'kys',
        'kill yourself', 'porn', 'blowjob', 'handjob', 'cumshot',

        // Tiếng Tây Ban Nha & Bồ Đào Nha (Spanish / Portuguese)
        'puta', 'puto', 'mierda', 'merda', 'cabron', 'cabrón', 'pendejo', 'pendeja',
        'chinga', 'chingar', 'chingada', 'joder', 'gilipollas', 'maricon', 'maricón',
        'coño', 'cono', 'culero', 'culera', 'verga', 'pinche', 'zorra', 'malparido',
        'hijueputa', 'hijo de puta', 'filho da puta', 'caralho', 'porra', 'fodase',
        'foda-se', 'arrombado', 'desgraçado', 'desgracado', 'cuzão', 'cuzao', 'babaca',
        'buceta', 'piroca', 'viado',

        // Tiếng Pháp (French)
        'putain', 'merde', 'connard', 'connasse', 'salope', 'enculé', 'encule',
        'nique', 'ntm', 'fdp', 'bâtard', 'batard', 'couille', 'bite', 'branleur',
        'pétasse', 'petasse', 'ta gueule', 'ferme ta gueule', 'fils de pute', 'bordel',

        // Tiếng Đức (German)
        'scheiße', 'scheisse', 'arschloch', 'hurensohn', 'fotze', 'schlampe',
        'wichser', 'fick', 'ficken', 'verpiss dich', 'missgeburt', 'drecksau',
        'vollidiot', 'bastard', 'kacke', 'nutte', 'hure',

        // Tiếng Ý (Italian)
        'cazzo', 'vaffanculo', 'puttana', 'stronzo', 'stronza', 'coglione',
        'troia', 'figlio di puttana', 'testa di cazzo', 'bastardo',

        // Tiếng Nga & Slav (Russian / Ukrainian / Polish)
        'блядь', 'блять', 'бля', 'сука', 'сучка', 'пиздец', 'пизда', 'хуй', 'хуйня', 'хуесос',
        'ебать', 'ебаный', 'ёбаный', 'еблан', 'уебан', 'мудак', 'пидор', 'пидорас',
        'гандон', 'шлюха', 'мразь', 'тварь', 'ублюдок', 'заткнись', 'нахуй', 'пошел нахуй',
        'пошёл нахуй', 'долбоеб', 'долбоёб', 'чмо',
        'kurwa', 'chuj', 'pierdol', 'pierdolić', 'pierdolic', 'jebać', 'jebac',
        'skurwysyn', 'cipa', 'dziwka', 'pizda',

        // Tiếng Indonesia / Malaysia
        'anjing', 'bangsat', 'kontol', 'memek', 'ngentot', 'bajingan', 'keparat',
        'brengsek', 'jancok', 'cukimai', 'pukimak', 'sundal', 'pantek', 'tolol', 'goblok',
        'kimak', 'lancau', 'bodoh', 'babi',

        // Tiếng Thổ Nhĩ Kỳ (Turkish)
        'orospu', 'siktir', 'amına', 'amina', 'piç', 'pic', 'yarrak',
        'orospu çocuğu', 'amk', 'sikim', 'götveren',

        // Tiếng Hindi Latin hóa (Hinglish)
        'madarchod', 'bhenchod', 'bhosdike', 'chutiya', 'gandu', 'randi',
        'harami', 'kamina', 'lauda', 'lund', 'bsdk',

        // Tiếng Nhật / Hàn phiên âm Romaji
        'bakayaro', 'shine', 'kuso', 'kusottare', 'shibal', 'ssibal', 'byungshin',
    ];

    // 2. Từ/cụm từ cho các ngôn ngữ không tách từ bằng dấu cách (Trung, Nhật, Hàn, Thái, Ả Rập)
    $substringWords = [
        // Tiếng Trung (Giản thể & Phồn thể)
        '操你妈', '肏你妈', '草泥马', '傻逼', '妈逼', '你妈逼', '他妈的', '狗娘养',
        '去死', '死全家', '婊子', '臭婊子', '贱人', '畜生', '混蛋', '王八蛋',
        '煞笔', '脑残', '滚蛋', '屌丝', '鸡巴', '操蛋', '干你娘', '幹你娘',
        '靠北', '智障', '白痴', '傻B', '妈的', 'cnm', 'nmsl', 'sb',

        // Tiếng Nhật (日本語)
        '死ね', 'しね', 'お前死ね', 'くたばれ', 'くそ', 'クソ', 'クソ野郎',
        '馬鹿野郎', 'バカヤロー', 'ちくしょう', '畜生', 'キモい', 'ぶす', 'ブス',
        'クズ', 'カス', 'ファック', 'ビッチ', 'ざけんな', 'ふざけんな',
        'まんこ', 'ちんこ', 'やりまん', 'きもい',

        // Tiếng Hàn (한국어)
        '씨발', '시발', 'ㅅㅂ', 'ㅆㅂ', '병신', 'ㅂㅅ', '개새끼', '새끼',
        '미친놈', '미친년', '지랄', 'ㅈㄹ', '꺼져', '닥쳐', '느금마',
        '걸레', '창녀', '엿먹어', '존나', '호로자식', '개같은', '썅',

        // Tiếng Thái (ภาษาไทย)
        'เหี้ย', 'ไอ้เหี้ย', 'ควย', 'เย็ด', 'สัส', 'ไอ้สัส', 'อีดอก', 'ดอกทอง',
        'ระยำ', 'สถุล', 'จัญไร', 'สันดาน', 'หน้าหี', 'พ่อมึงตาย', 'แม่มึง', 'ชาติหมา',

        // Tiếng Ả Rập (العربية)
        'شرموطة', 'ابن الكلب', 'يلعن', 'منيوك', 'قحبة', 'حقير', 'عرص', 'كسمك',
    ];

    $matched = [];

    foreach ($boundaryWords as $word) {
        $escaped = preg_quote($word, '/');
        $regex = '/(?<![\p{L}\p{N}])' . $escaped . '(?![\p{L}\p{N}])/iu';
        foreach ($targets as $target) {
            if (preg_match($regex, $target)) {
                $matched[] = $word;
                break;
            }
        }
    }

    foreach ($substringWords as $word) {
        // Riêng viết tắt Latin ngắn trong nhóm substring (cnm, nmsl, sb) chỉ khớp theo biên chữ
        if (preg_match('/^[a-z0-9]+$/i', $word)) {
            $regex = '/(?<![\p{L}\p{N}])' . preg_quote($word, '/') . '(?![\p{L}\p{N}])/iu';
            foreach ($targets as $target) {
                if (preg_match($regex, $target)) {
                    $matched[] = $word;
                    break;
                }
            }
            continue;
        }

        foreach ($targets as $target) {
            if (mb_stripos($target, $word, 0, 'UTF-8') !== false) {
                $matched[] = $word;
                break;
            }
        }
    }

    $matched = array_values(array_unique($matched));

    return [
        'is_sensitive' => !empty($matched),
        'matched'      => $matched,
    ];
}

/**
 * Hiển thị popup con Pokémon khóc khi người dùng bình luận nội dung phản cảm / nhạy cảm.
 */
function renderSensitiveCommentPokemonModal(): void
{
    if (empty($_SESSION['comment_sensitive_warning'])) {
        return;
    }

    $warning = $_SESSION['comment_sensitive_warning'];
    unset($_SESSION['comment_sensitive_warning']);

    $postTitle = htmlspecialchars((string)($warning['post_title'] ?? ''), ENT_QUOTES, 'UTF-8');
    ?>
    <style>
        .dy-cry-overlay {
            position: fixed;
            inset: 0;
            z-index: 99999;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 16px;
            background: rgba(15, 23, 42, 0.72);
            backdrop-filter: blur(5px);
            -webkit-backdrop-filter: blur(5px);
            animation: dyCryFadeIn 0.25s ease forwards;
        }

        .dy-cry-card {
            position: relative;
            width: 100%;
            max-width: 440px;
            background: linear-gradient(180deg, #fffbeb 0%, #ffffff 42%);
            border: 3px solid #f59e0b;
            border-radius: 20px;
            padding: 26px 24px 22px;
            text-align: center;
            box-shadow: 0 22px 50px rgba(0, 0, 0, 0.35);
            font-family: Arial, sans-serif;
            animation: dyCryPop 0.35s cubic-bezier(0.22, 1, 0.36, 1) forwards;
        }

        .dy-cry-speech {
            display: inline-block;
            position: relative;
            background: #fee2e2;
            color: #b91c1c;
            border: 2px solid #ef4444;
            border-radius: 999px;
            padding: 7px 18px;
            font-size: 14px;
            font-weight: 800;
            letter-spacing: 0.3px;
            margin-bottom: 10px;
            box-shadow: 0 4px 12px rgba(239, 68, 68, 0.18);
        }

        .dy-cry-pokemon-wrap {
            width: 175px;
            height: 165px;
            margin: 0 auto 8px;
            animation: dyCrySob 0.9s ease-in-out infinite;
        }

        .dy-cry-tear {
            animation: dyCryTearFall 1.05s ease-in infinite;
        }

        .dy-cry-tear-delay {
            animation: dyCryTearFall 1.05s ease-in 0.45s infinite;
        }

        .dy-cry-ear-l {
            transform-origin: 60px 58px;
            animation: dyCryEarL 0.9s ease-in-out infinite;
        }

        .dy-cry-ear-r {
            transform-origin: 140px 58px;
            animation: dyCryEarR 0.9s ease-in-out infinite;
        }

        .dy-cry-title {
            margin: 4px 0 8px;
            font-size: 20px;
            font-weight: 800;
            color: #dc2626;
        }

        .dy-cry-desc {
            margin: 0 0 12px;
            font-size: 14px;
            line-height: 1.55;
            color: #374151;
        }

        .dy-cry-post-pill {
            display: inline-block;
            max-width: 100%;
            background: #f3f4f6;
            color: #1f2937;
            border: 1px solid #d1d5db;
            border-radius: 8px;
            padding: 6px 12px;
            font-size: 13px;
            margin-bottom: 16px;
            word-break: break-word;
        }

        .dy-cry-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 100%;
            padding: 11px 18px;
            border: none;
            border-radius: 10px;
            background: linear-gradient(135deg, #ef4444, #dc2626);
            color: #ffffff;
            font-size: 15px;
            font-weight: 700;
            cursor: pointer;
            box-shadow: 0 6px 16px rgba(220, 38, 38, 0.3);
            transition: transform 0.15s ease, filter 0.15s ease;
        }

        .dy-cry-btn:hover {
            filter: brightness(1.05);
            transform: translateY(-1px);
        }

        @keyframes dyCryFadeIn {
            from { opacity: 0; }
            to { opacity: 1; }
        }

        @keyframes dyCryPop {
            from { opacity: 0; transform: scale(0.84) translateY(14px); }
            to { opacity: 1; transform: scale(1) translateY(0); }
        }

        @keyframes dyCrySob {
            0%, 100% { transform: translateY(0) scaleY(1); }
            25% { transform: translateY(3px) scaleY(0.97) scaleX(1.02); }
            50% { transform: translateY(-1px) scaleY(1.01); }
            75% { transform: translateY(3px) scaleY(0.97) scaleX(1.02); }
        }

        @keyframes dyCryTearFall {
            0% { opacity: 0; transform: translateY(0) scale(0.7); }
            25% { opacity: 1; transform: translateY(5px) scale(1); }
            100% { opacity: 0; transform: translateY(28px) scale(0.85); }
        }

        @keyframes dyCryEarL {
            0%, 100% { transform: rotate(-6deg); }
            50% { transform: rotate(-14deg); }
        }

        @keyframes dyCryEarR {
            0%, 100% { transform: rotate(6deg); }
            50% { transform: rotate(14deg); }
        }
    </style>

    <div id="dyCryModal" class="dy-cry-overlay" role="alertdialog" aria-modal="true" aria-labelledby="dyCryTitle">
        <div class="dy-cry-card">
            <div class="dy-cry-speech">💬 "Hu hu... Ngôn từ nhạy cảm!"</div>

            <div class="dy-cry-pokemon-wrap">
                <svg viewBox="0 0 200 185" width="100%" height="100%" aria-hidden="true">
                    <!-- Tai trái cụp xuống -->
                    <g class="dy-cry-ear-l">
                        <path d="M 58 60 C 32 45, 16 62, 22 86 C 32 82, 46 76, 62 72 Z" fill="#facc15" stroke="#1f2937" stroke-width="4" stroke-linejoin="round" />
                        <path d="M 22 86 C 19 76, 23 66, 32 61 L 39 79 Z" fill="#1f2937" />
                    </g>

                    <!-- Tai phải cụp xuống -->
                    <g class="dy-cry-ear-r">
                        <path d="M 142 60 C 168 45, 184 62, 178 86 C 168 82, 154 76, 138 72 Z" fill="#facc15" stroke="#1f2937" stroke-width="4" stroke-linejoin="round" />
                        <path d="M 178 86 C 181 76, 177 66, 168 61 L 161 79 Z" fill="#1f2937" />
                    </g>

                    <!-- Thân & đầu Pokémon vàng dễ thương -->
                    <ellipse cx="100" cy="144" rx="46" ry="30" fill="#fde047" stroke="#1f2937" stroke-width="4" />
                    <circle cx="100" cy="88" r="52" fill="#facc15" stroke="#1f2937" stroke-width="4" />

                    <!-- Ánh sáng trán -->
                    <ellipse cx="82" cy="54" rx="16" ry="7" fill="#fef08a" opacity="0.8" transform="rotate(-18 82 54)" />

                    <!-- Má hồng -->
                    <circle cx="62" cy="100" r="10.5" fill="#f87171" opacity="0.9" />
                    <circle cx="138" cy="100" r="10.5" fill="#f87171" opacity="0.9" />

                    <!-- Mắt rưng rưng nước mắt -->
                    <ellipse cx="77" cy="84" rx="10" ry="11.5" fill="#1f2937" />
                    <ellipse cx="123" cy="84" rx="10" ry="11.5" fill="#1f2937" />
                    <circle cx="74" cy="80" r="3.8" fill="#ffffff" />
                    <circle cx="120" cy="80" r="3.8" fill="#ffffff" />
                    <circle cx="80" cy="89" r="2.2" fill="#93c5fd" />
                    <circle cx="126" cy="89" r="2.2" fill="#93c5fd" />

                    <!-- Lông mày nhíu buồn -->
                    <path d="M 65 70 Q 76 74 87 67" fill="none" stroke="#1f2937" stroke-width="3.5" stroke-linecap="round" />
                    <path d="M 135 70 Q 124 74 113 67" fill="none" stroke="#1f2937" stroke-width="3.5" stroke-linecap="round" />

                    <!-- Dòng nước mắt đọng dưới mắt -->
                    <ellipse cx="77" cy="94" rx="8" ry="3" fill="#60a5fa" opacity="0.85" />
                    <ellipse cx="123" cy="94" rx="8" ry="3" fill="#60a5fa" opacity="0.85" />

                    <!-- Giọt nước mắt rơi -->
                    <path class="dy-cry-tear" d="M 76 96 C 72 103, 72 109, 76 109 C 80 109, 80 103, 76 96 Z" fill="#38bdf8" stroke="#0284c7" stroke-width="1.5" />
                    <path class="dy-cry-tear-delay" d="M 124 96 C 120 103, 120 109, 124 109 C 128 109, 128 103, 124 96 Z" fill="#38bdf8" stroke="#0284c7" stroke-width="1.5" />

                    <!-- Mũi & Miệng mếu khóc -->
                    <polygon points="97,95 103,95 100,98" fill="#1f2937" />
                    <path d="M 88 112 Q 100 101 112 112" fill="none" stroke="#1f2937" stroke-width="3.5" stroke-linecap="round" />
                    <ellipse cx="100" cy="113" rx="6" ry="4" fill="#fb7185" stroke="#1f2937" stroke-width="2" />

                    <!-- Hai tay nhỏ ôm mặt -->
                    <ellipse cx="76" cy="130" rx="10" ry="7" fill="#facc15" stroke="#1f2937" stroke-width="3" transform="rotate(-25 76 130)" />
                    <ellipse cx="124" cy="130" rx="10" ry="7" fill="#facc15" stroke="#1f2937" stroke-width="3" transform="rotate(25 124 130)" />
                </svg>
            </div>

            <h3 class="dy-cry-title" id="dyCryTitle">Phát hiện ngôn từ nhạy cảm!</h3>

            <p class="dy-cry-desc">
                Bình luận của bạn có chứa từ ngữ phản cảm hoặc thiếu lịch sự nên chưa được đăng.
                Hãy chỉnh sửa lại cho văn minh hơn nhé!
            </p>

            <?php if ($postTitle !== ''): ?>
                <div class="dy-cry-post-pill">
                    Bài viết: <strong><?= $postTitle ?></strong>
                </div>
            <?php endif; ?>

            <button type="button" class="dy-cry-btn" id="dyCryCloseBtn">
                Mình hiểu rồi, để mình sửa lại
            </button>
        </div>
    </div>

    <script>
        (function () {
            var modal = document.getElementById('dyCryModal');
            var closeBtn = document.getElementById('dyCryCloseBtn');
            if (!modal) return;

            function closeCryModal() {
                if (modal.parentNode) {
                    modal.parentNode.removeChild(modal);
                }
                var textarea = document.querySelector('#comment_form textarea[name="content"], #editCommentContent');
                if (textarea) {
                    textarea.focus();
                }
            }

            if (closeBtn) {
                closeBtn.addEventListener('click', closeCryModal);
            }

            modal.addEventListener('click', function (e) {
                if (e.target === modal) {
                    closeCryModal();
                }
            });

            document.addEventListener('keydown', function onEsc(e) {
                if (e.key === 'Escape') {
                    closeCryModal();
                    document.removeEventListener('keydown', onEsc);
                }
            });
        })();
    </script>
    <?php
}
