<?php if ($joined): ?>
<details class="voice-rtc-fold voice-rtc-finish" data-voice-panel data-room-id="<?=(int)$rid?>" data-csrf="<?=e($_SESSION['csrf'])?>">
<summary class="voice-rtc-summary"><svg class="voice-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 14v-3a9 9 0 0 1 18 0v3M3 13h4v7H5a2 2 0 0 1-2-2zm18 0h-4v7h2a2 2 0 0 0 2-2z"/><path class="voice-slash" d="M3 3l18 18"/></svg><span>ボイスチャット</span><span data-voice-count>0 / 5 人</span></summary>
<section class="voice-rtc-panel voice-rtc-body">
<p data-voice-status role="status">接続状態を確認中</p>
<ul data-voice-list aria-label="ボイスチャット参加者"></ul>
<div class="voice-controls">
<button type="button" data-voice-join disabled><svg class="voice-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6 19.8 19.8 0 0 1-3.1-8.7A2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7l.8 3.2a2 2 0 0 1-.5 2.1L8.1 10.3a16 16 0 0 0 5.6 5.6l1.3-1.3a2 2 0 0 1 2.1-.5l3.2.8a2 2 0 0 1 1.7 2Z"/></svg><span class="voice-button-label">ボイスチャットに参加</span></button>
<button type="button" data-voice-mic aria-pressed="false" disabled><svg class="voice-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="9" y="2" width="6" height="12" rx="3"/><path d="M5 10v2a7 7 0 0 0 14 0v-2M12 19v3M8 22h8"/><path class="voice-slash" d="M3 3l18 18"/></svg><span class="voice-button-label">マイク OFF</span></button>
<button type="button" data-voice-speaker aria-pressed="true" disabled><svg class="voice-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 14v-3a9 9 0 0 1 18 0v3M3 13h4v7H5a2 2 0 0 1-2-2zm18 0h-4v7h2a2 2 0 0 0 2-2z"/><path class="voice-slash" d="M3 3l18 18"/></svg><span class="voice-button-label">スピーカー ON</span></button>
<button type="button" data-voice-leave disabled><svg class="voice-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 16l-1-3a2 2 0 0 1 .6-2.2 15 15 0 0 1 18.8 0A2 2 0 0 1 22 13l-1 3a2 2 0 0 1-2 1.3l-3-.7a2 2 0 0 1-1.5-2v-1.5a10 10 0 0 0-5 0v1.5a2 2 0 0 1-1.5 2l-3 .7A2 2 0 0 1 3 16Z"/></svg><span class="voice-button-label">切断</span></button>
</div>
<p class="voice-note">最大5人・マイク初期OFF・サーバー側録音なし</p>
</section>
</details>
<?php endif; ?>
