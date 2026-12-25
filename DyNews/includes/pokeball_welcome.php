<?php

/**
 * Hiển thị hiệu ứng trái bóng Pokémon mở ra khi đăng nhập thành công (chạy 1 lần theo session).
 */
function renderLoginPokeballAnimation(?string $displayName = null): void
{
    if (empty($_SESSION['show_pokeball_intro'])) {
        return;
    }

    unset($_SESSION['show_pokeball_intro']);

    if ($displayName === null || trim($displayName) === '') {
        $user = function_exists('currentUser') ? currentUser() : null;
        $displayName = $user ? (string)($user['full_name'] ?: $user['username'] ?: '') : '';
    }

    $safeName = htmlspecialchars(trim((string)$displayName), ENT_QUOTES, 'UTF-8');
    $greeting = $safeName !== '' ? "Chào mừng trở lại, {$safeName}!" : "Chào mừng bạn đến với DyNews!";
    ?>
    <style>
        .dy-pokeball-overlay {
            position: fixed;
            inset: 0;
            z-index: 99999;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            background: radial-gradient(circle at center, rgba(30, 41, 59, 0.86) 0%, rgba(15, 23, 42, 0.94) 100%);
            backdrop-filter: blur(6px);
            -webkit-backdrop-filter: blur(6px);
            cursor: pointer;
            user-select: none;
            overflow: hidden;
            opacity: 1;
            transition: opacity 0.45s ease, transform 0.45s ease;
        }

        .dy-pokeball-overlay.is-closing {
            opacity: 0;
            transform: scale(1.04);
            pointer-events: none;
        }

        .dy-pokeball-stage {
            position: relative;
            width: 240px;
            height: 240px;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .dy-pokeball-shadow {
            position: absolute;
            bottom: 18px;
            width: 132px;
            height: 22px;
            border-radius: 50%;
            background: rgba(0, 0, 0, 0.48);
            filter: blur(5px);
            animation: dyPokeballShadow 2.8s ease forwards;
        }

        .dy-pokeball-beam {
            position: absolute;
            width: 190px;
            height: 190px;
            border-radius: 50%;
            background: radial-gradient(circle, rgba(255, 255, 255, 0.96) 0%, rgba(253, 224, 71, 0.75) 35%, rgba(56, 189, 248, 0.3) 65%, rgba(255, 255, 255, 0) 78%);
            opacity: 0;
            transform: scale(0.2);
            pointer-events: none;
            animation: dyPokeballBeam 1.2s cubic-bezier(0.22, 1, 0.36, 1) 1.05s forwards;
        }

        .dy-pokeball-ring {
            position: absolute;
            width: 150px;
            height: 150px;
            border-radius: 50%;
            border: 4px solid rgba(253, 224, 71, 0.9);
            box-shadow: 0 0 24px rgba(253, 224, 71, 0.8);
            opacity: 0;
            transform: scale(0.4);
            pointer-events: none;
            animation: dyPokeballRing 0.85s ease-out 1.08s forwards;
        }

        .dy-pokeball-shell {
            position: relative;
            width: 188px;
            height: 188px;
            transform-origin: center center;
            animation: dyPokeballDropAndWobble 1.08s cubic-bezier(0.22, 1, 0.36, 1) forwards;
        }

        .dy-pokeball-half {
            position: absolute;
            inset: 0;
            width: 100%;
            height: 100%;
            overflow: visible;
        }

        .dy-pokeball-bottom {
            z-index: 1;
            animation: dyPokeballOpenBottom 0.65s cubic-bezier(0.22, 1, 0.36, 1) 1.05s forwards;
        }

        .dy-pokeball-top {
            z-index: 3;
            transform-origin: 24% 50%;
            animation: dyPokeballOpenTop 0.72s cubic-bezier(0.22, 1, 0.36, 1) 1.05s forwards;
        }

        .dy-pokeball-inner-core {
            position: absolute;
            left: 50%;
            top: 50%;
            width: 146px;
            height: 46px;
            margin-left: -73px;
            margin-top: -23px;
            border-radius: 50%;
            z-index: 2;
            background: radial-gradient(circle, #ffffff 10%, #fef08a 55%, rgba(253, 224, 71, 0) 100%);
            opacity: 0;
            filter: blur(2px);
            animation: dyPokeballInnerCore 0.9s ease-out 1.02s forwards;
        }

        .dy-pokeball-btn-core {
            fill: #e2e8f0;
            animation: dyPokeballBtnCharge 1.1s ease forwards;
        }

        .dy-pokeball-particles {
            position: absolute;
            inset: 0;
            pointer-events: none;
            z-index: 4;
        }

        .dy-pokeball-spark {
            position: absolute;
            left: 50%;
            top: 50%;
            width: 10px;
            height: 10px;
            border-radius: 50%;
            opacity: 0;
            transform: translate(-50%, -50%) scale(0);
            animation: dyPokeballSpark var(--dur, 0.85s) cubic-bezier(0.16, 1, 0.3, 1) var(--delay, 1.08s) forwards;
        }

        .dy-pokeball-message {
            margin-top: 10px;
            text-align: center;
            color: #ffffff;
            font-family: Arial, sans-serif;
            opacity: 0;
            transform: translateY(16px) scale(0.94);
            animation: dyPokeballMessage 0.55s cubic-bezier(0.22, 1, 0.36, 1) 1.18s forwards;
            padding: 0 20px;
        }

        .dy-pokeball-badge {
            display: inline-block;
            background: linear-gradient(135deg, #ef4444, #f59e0b);
            color: #ffffff;
            font-size: 13px;
            font-weight: bold;
            letter-spacing: 0.6px;
            text-transform: uppercase;
            padding: 6px 16px;
            border-radius: 999px;
            box-shadow: 0 4px 18px rgba(239, 68, 68, 0.45);
            margin-bottom: 10px;
        }

        .dy-pokeball-title {
            margin: 0 0 6px;
            font-size: 24px;
            font-weight: bold;
            text-shadow: 0 2px 12px rgba(0, 0, 0, 0.5);
        }

        .dy-pokeball-hint {
            margin: 0;
            font-size: 13px;
            color: rgba(226, 232, 240, 0.78);
        }

        @keyframes dyPokeballDropAndWobble {
            0% {
                opacity: 0;
                transform: translateY(-90px) scale(0.55);
            }
            24% {
                opacity: 1;
                transform: translateY(6px) scale(1.04);
            }
            34% {
                transform: translateY(0) scale(1);
            }
            48% {
                transform: rotate(-15deg) translateX(-7px);
            }
            64% {
                transform: rotate(13deg) translateX(7px);
            }
            78% {
                transform: rotate(-8deg) translateX(-4px);
            }
            90% {
                transform: rotate(0deg) scale(1.03);
            }
            100% {
                opacity: 1;
                transform: rotate(0deg) scale(1);
            }
        }

        @keyframes dyPokeballBtnCharge {
            0%, 35% {
                fill: #e2e8f0;
            }
            48%, 68% {
                fill: #ef4444;
            }
            58%, 78% {
                fill: #fde047;
            }
            92%, 100% {
                fill: #38bdf8;
            }
        }

        @keyframes dyPokeballOpenTop {
            0% {
                transform: translateY(0) rotate(0deg);
            }
            55% {
                transform: translateY(-58px) rotate(-28deg);
            }
            100% {
                transform: translateY(-52px) rotate(-24deg);
            }
        }

        @keyframes dyPokeballOpenBottom {
            0% {
                transform: translateY(0) rotate(0deg);
            }
            100% {
                transform: translateY(14px) rotate(4deg);
            }
        }

        @keyframes dyPokeballInnerCore {
            0% {
                opacity: 0;
                transform: scale(0.3);
            }
            40% {
                opacity: 1;
                transform: scale(1.15);
            }
            100% {
                opacity: 0.92;
                transform: scale(1);
            }
        }

        @keyframes dyPokeballBeam {
            0% {
                opacity: 0;
                transform: scale(0.2);
            }
            30% {
                opacity: 1;
                transform: scale(1.35);
            }
            100% {
                opacity: 0.18;
                transform: scale(1.9);
            }
        }

        @keyframes dyPokeballRing {
            0% {
                opacity: 0.95;
                transform: scale(0.45);
            }
            100% {
                opacity: 0;
                transform: scale(2.6);
            }
        }

        @keyframes dyPokeballSpark {
            0% {
                opacity: 0;
                transform: translate(-50%, -50%) scale(0.2);
            }
            20% {
                opacity: 1;
            }
            100% {
                opacity: 0;
                transform: translate(calc(-50% + var(--tx)), calc(-50% + var(--ty))) scale(1.15);
            }
        }

        @keyframes dyPokeballShadow {
            0% {
                opacity: 0;
                transform: scale(0.4);
            }
            28% {
                opacity: 0.9;
                transform: scale(1);
            }
            100% {
                opacity: 0.65;
                transform: scale(1.08);
            }
        }

        @keyframes dyPokeballMessage {
            0% {
                opacity: 0;
                transform: translateY(18px) scale(0.94);
            }
            100% {
                opacity: 1;
                transform: translateY(0) scale(1);
            }
        }

        @media (prefers-reduced-motion: reduce) {
            .dy-pokeball-shell,
            .dy-pokeball-top,
            .dy-pokeball-bottom,
            .dy-pokeball-beam,
            .dy-pokeball-ring,
            .dy-pokeball-inner-core,
            .dy-pokeball-spark,
            .dy-pokeball-shadow,
            .dy-pokeball-message,
            .dy-pokeball-btn-core {
                animation-duration: 0.01ms !important;
                animation-delay: 0ms !important;
            }
        }
    </style>

    <div id="dyPokeballOverlay" class="dy-pokeball-overlay" role="dialog" aria-label="Đăng nhập thành công">
        <div class="dy-pokeball-stage">
            <div class="dy-pokeball-shadow"></div>
            <div class="dy-pokeball-beam"></div>
            <div class="dy-pokeball-ring"></div>
            <div class="dy-pokeball-particles" id="dyPokeballParticles"></div>

            <div class="dy-pokeball-shell">
                <div class="dy-pokeball-inner-core"></div>

                <!-- Nửa dưới màu trắng -->
                <svg class="dy-pokeball-half dy-pokeball-bottom" viewBox="0 0 200 200" aria-hidden="true">
                    <defs>
                        <linearGradient id="dyPokeWhiteGrad" x1="0%" y1="0%" x2="0%" y2="100%">
                            <stop offset="0%" stop-color="#ffffff" />
                            <stop offset="70%" stop-color="#f1f5f9" />
                            <stop offset="100%" stop-color="#cbd5e1" />
                        </linearGradient>
                    </defs>
                    <ellipse cx="100" cy="100" rx="84" ry="18" fill="#1e293b" />
                    <ellipse cx="100" cy="100" rx="52" ry="10" fill="#fef08a" opacity="0.9" />
                    <path d="M 12,100 A 88,88 0 0,0 188,100 Z" fill="url(#dyPokeWhiteGrad)" stroke="#111827" stroke-width="8" stroke-linejoin="round" />
                    <line x1="12" y1="100" x2="188" y2="100" stroke="#111827" stroke-width="11" stroke-linecap="round" />
                </svg>

                <!-- Nửa trên màu đỏ + nút giữa -->
                <svg class="dy-pokeball-half dy-pokeball-top" viewBox="0 0 200 200" aria-hidden="true">
                    <defs>
                        <linearGradient id="dyPokeRedGrad" x1="20%" y1="0%" x2="80%" y2="100%">
                            <stop offset="0%" stop-color="#ff6b6b" />
                            <stop offset="55%" stop-color="#ef4444" />
                            <stop offset="100%" stop-color="#b91c1c" />
                        </linearGradient>
                    </defs>
                    <path d="M 12,100 A 88,88 0 0,1 188,100 Z" fill="url(#dyPokeRedGrad)" stroke="#111827" stroke-width="8" stroke-linejoin="round" />
                    <path d="M 38,68 C 52,38 82,28 112,30" fill="none" stroke="#ffffff" stroke-width="9" stroke-linecap="round" opacity="0.4" />
                    <circle cx="46" cy="52" r="5" fill="#ffffff" opacity="0.45" />
                    <line x1="12" y1="100" x2="188" y2="100" stroke="#111827" stroke-width="11" stroke-linecap="round" />
                    <circle cx="100" cy="100" r="25" fill="#111827" />
                    <circle cx="100" cy="100" r="17" fill="#ffffff" stroke="#111827" stroke-width="3" />
                    <circle cx="100" cy="100" r="9.5" class="dy-pokeball-btn-core" />
                </svg>
            </div>
        </div>

        <div class="dy-pokeball-message">
            <span class="dy-pokeball-badge">Đăng nhập thành công</span>
            <h2 class="dy-pokeball-title"><?= $greeting ?></h2>
            <p class="dy-pokeball-hint">Nhấn vào màn hình để tiếp tục ngay</p>
        </div>
    </div>

    <script>
        (function () {
            var overlay = document.getElementById('dyPokeballOverlay');
            var particleContainer = document.getElementById('dyPokeballParticles');
            if (!overlay) return;

            if (particleContainer) {
                var colors = ['#fde047', '#ffffff', '#38bdf8', '#fb7185', '#f59e0b'];
                var count = 18;
                for (var i = 0; i < count; i++) {
                    var spark = document.createElement('span');
                    spark.className = 'dy-pokeball-spark';
                    var angle = (Math.PI * 2 * i) / count + (Math.random() * 0.25 - 0.125);
                    var dist = 80 + Math.random() * 75;
                    var size = 6 + Math.random() * 7;
                    spark.style.width = size + 'px';
                    spark.style.height = size + 'px';
                    spark.style.background = colors[i % colors.length];
                    spark.style.boxShadow = '0 0 10px ' + colors[i % colors.length];
                    spark.style.setProperty('--tx', Math.cos(angle) * dist + 'px');
                    spark.style.setProperty('--ty', Math.sin(angle) * dist + 'px');
                    spark.style.setProperty('--dur', (0.7 + Math.random() * 0.4) + 's');
                    spark.style.setProperty('--delay', (1.06 + Math.random() * 0.14) + 's');
                    particleContainer.appendChild(spark);
                }
            }

            var closed = false;
            function closeOverlay() {
                if (closed) return;
                closed = true;
                overlay.classList.add('is-closing');
                setTimeout(function () {
                    if (overlay.parentNode) {
                        overlay.parentNode.removeChild(overlay);
                    }
                }, 460);
            }

            var timer = setTimeout(closeOverlay, 2900);

            overlay.addEventListener('click', function () {
                clearTimeout(timer);
                closeOverlay();
            });

            document.addEventListener('keydown', function onKeyDown(e) {
                if (e.key === 'Escape' || e.key === 'Enter' || e.key === ' ') {
                    clearTimeout(timer);
                    closeOverlay();
                    document.removeEventListener('keydown', onKeyDown);
                }
            });
        })();
    </script>
    <?php
}

/**
 * Hiển thị popup Pokémon ăn mừng dùng chung cho các thao tác thành công.
 */
function renderSuccessPokemonModal(
    string $title,
    string $subtitle,
    string $speech = '⚡ "Pikaa~! Đã thành công!"',
    string $buttonText = 'Tuyệt vời!',
    int $autoCloseMs = 0
): void {
    $safeTitle    = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
    $safeSubtitle = htmlspecialchars($subtitle, ENT_QUOTES, 'UTF-8');
    $safeSpeech   = htmlspecialchars($speech, ENT_QUOTES, 'UTF-8');
    $safeBtn      = htmlspecialchars($buttonText, ENT_QUOTES, 'UTF-8');
    ?>
    <style>
        .dy-happy-overlay {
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
            opacity: 1;
            transition: opacity 0.35s ease;
            animation: dyHappyFadeIn 0.25s ease forwards;
        }

        .dy-happy-overlay.is-closing {
            opacity: 0;
            pointer-events: none;
        }

        .dy-happy-card {
            position: relative;
            width: 100%;
            max-width: 440px;
            background: linear-gradient(180deg, #ecfdf5 0%, #ffffff 45%);
            border: 3px solid #10b981;
            border-radius: 20px;
            padding: 26px 24px 22px;
            text-align: center;
            box-shadow: 0 22px 50px rgba(0, 0, 0, 0.32);
            font-family: Arial, sans-serif;
            overflow: hidden;
            animation: dyHappyPop 0.38s cubic-bezier(0.22, 1, 0.36, 1) forwards;
        }

        .dy-happy-speech {
            display: inline-block;
            background: #d1fae5;
            color: #065f46;
            border: 2px solid #10b981;
            border-radius: 999px;
            padding: 7px 18px;
            font-size: 14px;
            font-weight: 800;
            margin-bottom: 10px;
            box-shadow: 0 4px 12px rgba(16, 185, 129, 0.2);
        }

        .dy-happy-stage {
            position: relative;
            width: 190px;
            height: 170px;
            margin: 0 auto 6px;
        }

        .dy-happy-pokemon {
            position: relative;
            z-index: 2;
            width: 100%;
            height: 100%;
            animation: dyHappyJump 0.85s ease-in-out infinite;
        }

        .dy-happy-ear-l {
            transform-origin: 64px 56px;
            animation: dyHappyEarL 0.85s ease-in-out infinite;
        }

        .dy-happy-ear-r {
            transform-origin: 136px 56px;
            animation: dyHappyEarR 0.85s ease-in-out infinite;
        }

        .dy-happy-spark {
            position: absolute;
            left: 50%;
            top: 50%;
            width: 9px;
            height: 9px;
            border-radius: 50%;
            z-index: 1;
            opacity: 0;
            animation: dyHappySpark 1.1s cubic-bezier(0.16, 1, 0.3, 1) var(--delay, 0.1s) forwards;
        }

        .dy-happy-title {
            margin: 4px 0 8px;
            font-size: 21px;
            font-weight: 800;
            color: #047857;
        }

        .dy-happy-desc {
            margin: 0 0 16px;
            font-size: 14px;
            line-height: 1.55;
            color: #374151;
        }

        .dy-happy-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 100%;
            padding: 11px 18px;
            border: none;
            border-radius: 10px;
            background: linear-gradient(135deg, #10b981, #059669);
            color: #ffffff;
            font-size: 15px;
            font-weight: 700;
            cursor: pointer;
            box-shadow: 0 6px 16px rgba(5, 150, 105, 0.3);
            transition: transform 0.15s ease, filter 0.15s ease;
        }

        .dy-happy-btn:hover {
            filter: brightness(1.05);
            transform: translateY(-1px);
        }

        @keyframes dyHappyFadeIn {
            from { opacity: 0; }
            to { opacity: 1; }
        }

        @keyframes dyHappyPop {
            from { opacity: 0; transform: scale(0.84) translateY(14px); }
            to { opacity: 1; transform: scale(1) translateY(0); }
        }

        @keyframes dyHappyJump {
            0%, 100% { transform: translateY(0) scale(1); }
            40% { transform: translateY(-11px) scale(1.03); }
            60% { transform: translateY(-8px) scale(1.02); }
        }

        @keyframes dyHappyEarL {
            0%, 100% { transform: rotate(-6deg); }
            50% { transform: rotate(6deg); }
        }

        @keyframes dyHappyEarR {
            0%, 100% { transform: rotate(6deg); }
            50% { transform: rotate(-6deg); }
        }

        @keyframes dyHappySpark {
            0% {
                opacity: 0;
                transform: translate(-50%, -50%) scale(0.3);
            }
            25% {
                opacity: 1;
            }
            100% {
                opacity: 0;
                transform: translate(calc(-50% + var(--tx)), calc(-50% + var(--ty))) scale(1.1);
            }
        }
    </style>

    <div id="dyHappyPwdModal" class="dy-happy-overlay" role="dialog" aria-modal="true" aria-labelledby="dyHappyPwdTitle">
        <div class="dy-happy-card">
            <div class="dy-happy-speech"><?= $safeSpeech ?></div>

            <div class="dy-happy-stage" id="dyHappyStage">
                <div class="dy-happy-pokemon">
                    <svg viewBox="0 0 200 185" width="100%" height="100%" aria-hidden="true">
                        <!-- Tai trái vểnh vui vẻ -->
                        <g class="dy-happy-ear-l">
                            <path d="M 65 56 C 48 22, 34 10, 26 16 C 24 28, 36 52, 56 68 Z" fill="#facc15" stroke="#1f2937" stroke-width="4" stroke-linejoin="round" />
                            <path d="M 26 16 C 32 14, 41 20, 48 31 L 34 40 C 28 29, 25 21, 26 16 Z" fill="#1f2937" />
                        </g>

                        <!-- Tai phải vểnh vui vẻ -->
                        <g class="dy-happy-ear-r">
                            <path d="M 135 56 C 152 22, 166 10, 174 16 C 176 28, 164 52, 144 68 Z" fill="#facc15" stroke="#1f2937" stroke-width="4" stroke-linejoin="round" />
                            <path d="M 174 16 C 168 14, 159 20, 152 31 L 166 40 C 172 29, 175 21, 174 16 Z" fill="#1f2937" />
                        </g>

                        <!-- Thân & đầu Pokémon -->
                        <ellipse cx="100" cy="146" rx="46" ry="29" fill="#fde047" stroke="#1f2937" stroke-width="4" />
                        <circle cx="100" cy="92" r="51" fill="#facc15" stroke="#1f2937" stroke-width="4" />

                        <!-- Ánh sáng trán -->
                        <ellipse cx="82" cy="59" rx="16" ry="7" fill="#fef08a" opacity="0.85" transform="rotate(-18 82 59)" />

                        <!-- Má hồng rạng rỡ -->
                        <circle cx="62" cy="103" r="10.5" fill="#fb7185" opacity="0.92" />
                        <circle cx="138" cy="103" r="10.5" fill="#fb7185" opacity="0.92" />

                        <!-- Mắt cười tít (^ ^) lấp lánh -->
                        <path d="M 67 88 Q 77 75 87 88" fill="none" stroke="#1f2937" stroke-width="4.5" stroke-linecap="round" />
                        <path d="M 113 88 Q 123 75 133 88" fill="none" stroke="#1f2937" stroke-width="4.5" stroke-linecap="round" />

                        <!-- Mũi & nụ cười rạng rỡ -->
                        <polygon points="97,95 103,95 100,98" fill="#1f2937" />
                        <path d="M 85 105 Q 100 124 115 105 Z" fill="#f43f5e" stroke="#1f2937" stroke-width="3" stroke-linejoin="round" />
                        <path d="M 92 113 Q 100 119 108 113" fill="none" stroke="#fda4af" stroke-width="3" stroke-linecap="round" />

                        <!-- Hai tay giơ lên ăn mừng -->
                        <ellipse cx="56" cy="126" rx="11" ry="7" fill="#facc15" stroke="#1f2937" stroke-width="3.2" transform="rotate(32 56 126)" />
                        <ellipse cx="144" cy="126" rx="11" ry="7" fill="#facc15" stroke="#1f2937" stroke-width="3.2" transform="rotate(-32 144 126)" />

                        <!-- Ngôi sao trang trí -->
                        <polygon points="34,104 37,111 44,111 38,115 40,122 34,118 28,122 30,115 24,111 31,111" fill="#10b981" />
                        <polygon points="166,102 169,109 176,109 170,113 172,120 166,116 160,120 162,113 156,109 163,109" fill="#f59e0b" />
                    </svg>
                </div>
            </div>

            <h3 class="dy-happy-title" id="dyHappyPwdTitle"><?= $safeTitle ?></h3>

            <p class="dy-happy-desc">
                <?= $safeSubtitle ?>
            </p>

            <button type="button" class="dy-happy-btn" id="dyHappyCloseBtn">
                <?= $safeBtn ?>
            </button>
        </div>
    </div>

    <script>
        (function () {
            var modal = document.getElementById('dyHappyPwdModal');
            var closeBtn = document.getElementById('dyHappyCloseBtn');
            var stage = document.getElementById('dyHappyStage');
            if (!modal) return;

            if (stage) {
                var colors = ['#10b981', '#facc15', '#38bdf8', '#fb7185', '#f59e0b'];
                for (var i = 0; i < 14; i++) {
                    var dot = document.createElement('span');
                    dot.className = 'dy-happy-spark';
                    var angle = (Math.PI * 2 * i) / 14;
                    var dist = 75 + Math.random() * 45;
                    dot.style.background = colors[i % colors.length];
                    dot.style.setProperty('--tx', Math.cos(angle) * dist + 'px');
                    dot.style.setProperty('--ty', Math.sin(angle) * dist + 'px');
                    dot.style.setProperty('--delay', (0.08 + Math.random() * 0.25) + 's');
                    stage.appendChild(dot);
                }
            }

            var closed = false;
            var autoCloseTimer = null;
            function closeHappyModal() {
                if (closed) return;
                closed = true;
                if (autoCloseTimer) clearTimeout(autoCloseTimer);
                modal.classList.add('is-closing');
                setTimeout(function () {
                    if (modal.parentNode) {
                        modal.parentNode.removeChild(modal);
                    }
                }, 360);
            }

            <?php if ($autoCloseMs > 0): ?>
            autoCloseTimer = setTimeout(closeHappyModal, <?= (int)$autoCloseMs ?>);
            <?php endif; ?>

            if (closeBtn) {
                closeBtn.addEventListener('click', closeHappyModal);
            }

            modal.addEventListener('click', function (e) {
                if (e.target === modal) {
                    closeHappyModal();
                }
            });

            document.addEventListener('keydown', function onKey(e) {
                if (e.key === 'Escape' || e.key === 'Enter' || e.key === ' ') {
                    closeHappyModal();
                    document.removeEventListener('keydown', onKey);
                }
            });
        })();
    </script>
    <?php
}

/**
 * Hiển thị popup Pokémon ăn mừng khi đổi / đặt lại mật khẩu thành công.
 */
function renderPasswordSuccessPokemonModal(string $message = 'Đổi mật khẩu thành công!'): void
{
    renderSuccessPokemonModal(
        $message,
        'Tài khoản của bạn đã được cập nhật mật khẩu mới an toàn. Đừng quên lưu lại mã khôi phục mới bên dưới nhé!',
        '⚡ "Pikaa~! Đã thành công!"',
        'Tuyệt vời!',
        0
    );
}

/**
 * Hiển thị popup Pokémon ăn mừng khi gửi bình luận thành công (chạy 1 lần theo session).
 */
function renderCommentSuccessPokemonModal(): void
{
    if (empty($_SESSION['comment_success_pokemon'])) {
        return;
    }

    $info = $_SESSION['comment_success_pokemon'];
    unset($_SESSION['comment_success_pokemon']);

    $postTitle = trim((string)($info['post_title'] ?? ''));
    $subtitle = $postTitle !== ''
        ? 'Bình luận của bạn cho bài viết "' . $postTitle . '" đã được đăng thành công!'
        : 'Bình luận của bạn đã được đăng thành công!';

    renderSuccessPokemonModal(
        'Bình luận thành công!',
        $subtitle,
        '⚡ "Pikaa~! Bình luận thành công!"',
        'Xem bình luận ngay',
        3200
    );
}

