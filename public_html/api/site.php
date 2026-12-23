<?php
// Public website: content, free website check, bookings, assistant, care plans.
require __DIR__ . '/_boot.php';
require_once APP_DIR . '/lib/site27.php';
api(function () {
  schema_map();   // creates the new tables on the first visit after an update
  $do = (string)($_GET['do'] ?? '');
  if ($do === 'content') return site_content();
  if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new ApiError('Method not allowed.', 405);
  require_same_site();
  $b = body_json(60_000);
  switch ($do) {
    case 'ad': return ad_hit($b);
    case 'check': return free_check($b);
    case 'book': return book_call($b);
    case 'chat': case 'chat-poll': case 'chat-human': case 'chat-details': case 'chat-push': case 'chat-key':
      require_once APP_DIR . '/lib/chat.php';
      switch ($do) {
        case 'chat': return chat_say($b);
        case 'chat-poll': return chat_poll($b);
        case 'chat-human': return chat_human($b);
        case 'chat-details': return chat_details($b);
        case 'chat-key': return ['key' => push_key()['public']];
        default: push_save((array)($b['sub'] ?? []), chat_mine($b)['id'], 'visitor'); return ['ok' => true];
      }
    case 'care': return care_join($b);
  }
  throw new ApiError('Unknown action.', 404);
});
