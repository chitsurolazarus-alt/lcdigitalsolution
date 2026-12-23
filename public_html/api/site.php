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
    case 'chat': return assistant_chat($b);
    case 'care': return care_join($b);
  }
  throw new ApiError('Unknown action.', 404);
});
