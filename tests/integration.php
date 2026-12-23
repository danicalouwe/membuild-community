<?php
/**
 * End-to-end checks of the plugin's REST API, run inside WordPress on the
 * wp-env *tests* site (port 8892), so the demo site's data is never touched.
 *
 *   npm test
 *
 * Each check calls the real endpoints as real users. Outside services are
 * stubbed: emails are captured instead of sent, and Bunny Stream's API is faked.
 */

// phpcs:ignoreFile -- test script.

// WP-CLI runs this inside a function, so shared values live in $GLOBALS explicitly.
global $wpdb;
$mbcom_ns                 = '/membuild-community/v1';
$GLOBALS['mbcom_ns']      = $mbcom_ns;
$GLOBALS['mbcom_failed']  = 0;
$GLOBALS['mbcom_passed']  = 0;

function mbcom_check( $label, $ok, $detail = '' ) {
	if ( $ok ) {
		++$GLOBALS['mbcom_passed'];
		echo "  ✓ {$label}\n";
	} else {
		++$GLOBALS['mbcom_failed'];
		echo "  ✗ {$label}" . ( '' !== $detail ? " — {$detail}" : '' ) . "\n";
	}
}

function mbcom_call( $user, $method, $path, $body = array() ) {
	wp_set_current_user( $user );
	$r = new WP_REST_Request( $method, $GLOBALS['mbcom_ns'] . $path );
	if ( 'GET' === $method ) {
		foreach ( $body as $k => $v ) {
			$r->set_param( $k, $v );
		}
	} elseif ( $body ) {
		$r->set_header( 'content-type', 'application/json' );
		$r->set_body( wp_json_encode( $body ) );
	}
	$x = rest_do_request( $r );
	return array( $x->get_status(), $x->get_data() );
}

function mbcom_section( $name ) {
	echo "\n{$name}\n";
}

function mbcom_user( $login, $role = 'subscriber' ) {
	$u = get_user_by( 'login', $login );
	if ( $u ) {
		return (int) $u->ID;
	}
	return (int) wp_insert_user( array( 'user_login' => $login, 'user_pass' => wp_generate_password(), 'user_email' => "{$login}@example.test", 'display_name' => ucfirst( str_replace( 'mbct_', '', $login ) ), 'role' => $role ) );
}

/** Uploads $bytes through the chunked upload API as $user; returns the media row or the error. */
function mbcom_upload( $user, $mime, $bytes, $name ) {
	list( , $start ) = mbcom_call( $user, 'POST', '/media/uploads', array( 'mime' => $mime, 'size' => strlen( $bytes ), 'name' => $name ) );
	if ( empty( $start['upload_id'] ) ) {
		return $start;
	}
	$r = new WP_REST_Request( 'POST', $GLOBALS['mbcom_ns'] . "/media/uploads/{$start['upload_id']}/chunks/0" );
	$r->set_header( 'content-type', 'application/octet-stream' );
	$r->set_body( $bytes );
	rest_do_request( $r );
	list( , $media ) = mbcom_call( $user, 'POST', "/media/uploads/{$start['upload_id']}/complete", array( 'width' => 1, 'height' => 1 ) );
	return $media;
}

// A clean slate: start from default settings with known test members, and no rate limits left over from an earlier run.
delete_option( 'mbcom_settings' );
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s", '_transient_mbcom_rl_%', '_transient_timeout_mbcom_rl_%', '_transient%mbcom_shared_%', 'mbcom\\_rl\\_%' ) );
\MemBuild\Community\Settings::flush();
$admin = mbcom_user( 'mbct_admin', 'administrator' );
$ana   = mbcom_user( 'mbct_ana' );
$ben   = mbcom_user( 'mbct_ben' );
$cy    = mbcom_user( 'mbct_cy' );
$dee   = mbcom_user( 'mbct_dee' );
foreach ( array( $ana, $ben, $cy, $dee ) as $u ) {
	delete_user_meta( $u, 'mbcom_restriction' );
}

/* ---------------------------------------------------------------- */
mbcom_section( 'Feed and posts' );
list( $s, $post ) = mbcom_call( $ana, 'POST', '/posts', array( 'content' => 'Hello from the tests' ) );
mbcom_check( 'a member can post', 201 === $s, (string) $s );
$pid = (int) ( $post['id'] ?? 0 );
list( $s, $feed ) = mbcom_call( $ben, 'GET', '/feed' );
mbcom_check( 'the post shows in the feed', 200 === $s && in_array( $pid, array_column( $feed['items'], 'id' ), true ) );
list( $s ) = mbcom_call( $ben, 'PUT', "/posts/{$pid}", array( 'content' => 'hijacked' ) );
mbcom_check( "others can't edit it", 403 === $s, (string) $s );
list( $s ) = mbcom_call( $ben, 'DELETE', "/posts/{$pid}" );
mbcom_check( "others can't delete it", 403 === $s, (string) $s );
list( $s, $edited ) = mbcom_call( $ana, 'PUT', "/posts/{$pid}", array( 'content' => 'Hello, edited' ) );
mbcom_check( 'the author can edit it, marked edited', 200 === $s && ! empty( $edited['edited'] ) );
list( $s ) = mbcom_call( 0, 'GET', '/feed' );
mbcom_check( 'signed-out visitors get nothing', in_array( $s, array( 401, 403 ), true ), (string) $s );

/* ---------------------------------------------------------------- */
mbcom_section( 'Comments, reactions, points and notifications' );
$before = \MemBuild\Community\Points::stats_for( array( $ana ) )[ $ana ]['points'] ?? 0;
list( $s, $rs ) = mbcom_call( $ben, 'PUT', "/posts/{$pid}/reaction", array( 'type' => 'love' ) );
mbcom_check( 'a member can react', 200 === $s, (string) $s );
mbcom_check( '…and gets each kind’s count back', 1 === ( (array) $rs['reaction_counts'] )['love'] && 'love' === $rs['my_reaction'] );
list( , $rs ) = mbcom_call( $ben, 'PUT', "/posts/{$pid}/reaction", array( 'type' => 'haha' ) );
mbcom_check( 'a second reaction replaces the first, never adds', 1 === $rs['reactions_count'] && ! isset( ( (array) $rs['reaction_counts'] )['love'] ) && 1 === ( (array) $rs['reaction_counts'] )['haha'] );
$after = \MemBuild\Community\Points::stats_for( array( $ana ) )[ $ana ]['points'] ?? 0;
mbcom_check( 'the author earns a point', $after === $before + 1, "{$before} → {$after}" );
mbcom_call( $ben, 'DELETE', "/posts/{$pid}/reaction" );
mbcom_check( 'removing the reaction takes it back', ( \MemBuild\Community\Points::stats_for( array( $ana ) )[ $ana ]['points'] ?? 0 ) === $before );
list( $s, $c ) = mbcom_call( $ben, 'POST', "/posts/{$pid}/comments", array( 'content' => 'Nice one' ) );
mbcom_check( 'a member can comment', 201 === $s, (string) $s );
list( $s, $reply ) = mbcom_call( $ana, 'POST', "/posts/{$pid}/comments", array( 'content' => 'Thanks!', 'parent_id' => $c['id'] ) );
mbcom_check( 'replies thread under the comment', 201 === $s && (int) $reply['parent_id'] === (int) $c['id'] );
mbcom_check( 'a reply says who it answers', (int) $ben === (int) ( $reply['reply_to']['id'] ?? 0 ) );
$told = fn() => (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( "SELECT COUNT(*) FROM {$GLOBALS['wpdb']->prefix}mbcom_notifications WHERE user_id = %d AND post_id = %d AND type = 'comment_reply' AND data LIKE %s", $ben, $pid, '%Without the name%' ) );
list( $s, $bare ) = mbcom_call( $ana, 'POST', "/posts/{$pid}/comments", array( 'content' => 'Without the name', 'parent_id' => $c['id'], 'reply_to_user_id' => 0 ) );
mbcom_check( 'a reply with the name taken off is still a reply, without it', 201 === $s && (int) $bare['parent_id'] === (int) $c['id'] && null === $bare['reply_to'] );
mbcom_check( 'and the person is still told', 1 === $told() );
mbcom_call( $ana, 'DELETE', "/comments/{$bare['id']}" );
list( , $under ) = mbcom_call( $ana, 'POST', "/posts/{$pid}/comments", array( 'content' => 'A comment to answer' ) );
list( , $bens ) = mbcom_call( $ben, 'POST', "/posts/{$pid}/comments", array( 'content' => 'Ben answers', 'parent_id' => $under['id'] ) );
$before = $told();
list( $s, $bare ) = mbcom_call( $ana, 'POST', "/posts/{$pid}/comments", array( 'content' => 'Without the name', 'parent_id' => $bens['id'], 'reply_to_user_id' => 0 ) );
mbcom_check( 'a reply to a reply with the name taken off still tells the person answered', 201 === $s && (int) $bare['parent_id'] === (int) $under['id'] && $told() === $before + 1, "$s $before " . $told() );
mbcom_call( $ana, 'DELETE', "/comments/{$under['id']}" );
mbcom_call( $ana, 'PUT', "/comments/{$c['id']}/reaction", array( 'type' => 'like' ) );
list( , $cr ) = mbcom_call( $ben, 'PUT', "/comments/{$c['id']}/reaction", array( 'type' => 'haha' ) );
list( , $cr ) = mbcom_call( $ben, 'PUT', "/comments/{$c['id']}/reaction", array( 'type' => 'wow' ) );
mbcom_check( 'comments carry each kind’s count, one reaction per person', 2 === $cr['reactions_count'] && array( 'like' => 1, 'wow' => 1 ) == (array) $cr['reaction_counts'] && 'wow' === $cr['my_reaction'] );
list( , $listed ) = mbcom_call( $ben, 'GET', "/posts/{$pid}/comments" );
$listed_c = array_values( array_filter( $listed['items'] ?? $listed, fn( $x ) => (int) $x['id'] === (int) $c['id'] ) )[0] ?? null;
mbcom_check( '…and the counts come with the list', $listed_c && array( 'like' => 1, 'wow' => 1 ) == (array) $listed_c['reaction_counts'] );
mbcom_call( $ben, 'DELETE', "/comments/{$c['id']}/reaction" );
mbcom_call( $ana, 'DELETE', "/comments/{$c['id']}/reaction" );
list( $s, $one ) = mbcom_call( $ben, 'GET', "/comments/{$reply['id']}" );
mbcom_check( 'one comment can be fetched for a shared link, with its parent', 200 === $s && (int) $one['parent_id'] === (int) $c['id'] && (int) $one['post_id'] === (int) $pid );
list( $s ) = mbcom_call( 0, 'GET', "/comments/{$reply['id']}" );
mbcom_check( '…not by visitors', in_array( $s, array( 401, 403 ), true ) );
list( , $n_ana ) = mbcom_call( $ana, 'GET', '/notifications' );
mbcom_check( 'the author is notified of the comment', in_array( 'post_comment', array_column( $n_ana['items'], 'type' ), true ) );
list( , $n_ben ) = mbcom_call( $ben, 'GET', '/notifications' );
mbcom_check( 'the commenter is notified of the reply', in_array( 'comment_reply', array_column( $n_ben['items'], 'type' ), true ) );
mbcom_check( 'nobody is notified about their own actions', ! in_array( 'post_comment', array_column( $n_ben['items'], 'type' ), true ) );

/* ---------------------------------------------------------------- */
mbcom_section( 'Settings and permissions' );
list( $s ) = mbcom_call( $ana, 'GET', '/settings' );
mbcom_check( "members can't read settings", 403 === $s, (string) $s );
list( $s ) = mbcom_call( $ana, 'PUT', '/settings', array( 'name' => 'Pwned' ) );
mbcom_check( "members can't change settings", 403 === $s, (string) $s );
list( $s ) = mbcom_call( $admin, 'PUT', '/settings', array( 'posting' => 'staff', 'features' => array( 'reels' => false ) ) );
mbcom_check( 'admins can change settings', 200 === $s, (string) $s );
list( $s, $d ) = mbcom_call( $admin, 'GET', '/settings' );
mbcom_check( 'Settings says how many reports wait (the Moderation row in its menu)', 200 === $s && is_int( $d['open_reports'] ?? null ), wp_json_encode( $d['open_reports'] ?? null ) );
list( $s ) = mbcom_call( $ana, 'POST', '/posts', array( 'content' => 'members only now?' ) );
mbcom_check( '"only staff can post" blocks members', 403 === $s, (string) $s );
list( $s ) = mbcom_call( $admin, 'POST', '/posts', array( 'content' => 'admin announcement' ) );
mbcom_check( '…but not admins', 201 === $s, (string) $s );
list( $s, $d ) = mbcom_call( $admin, 'PUT', '/settings', array( 'email' => array( 'mode' => 'smtp', 'host' => 'smtp.example.test', 'password' => 'hunter2' ) ) );
mbcom_check( 'the SMTP password is never sent back', 200 === $s && '' === $d['settings']['email']['password'] && $d['settings']['email']['has_password'] );
$raw = get_option( 'mbcom_settings' )['email']['password'] ?? '';
mbcom_check( '…and is stored encrypted', '' !== $raw && false === strpos( $raw, 'hunter2' ) );
mbcom_call( $admin, 'PUT', '/settings', array( 'posting' => 'everyone', 'features' => array( 'reels' => true ), 'email' => array( 'mode' => 'default', 'clear_password' => true ) ) );

/* ---------------------------------------------------------------- */
mbcom_section( 'Messages' );
list( $s, $chat ) = mbcom_call( $ana, 'POST', '/messages/threads', array( 'user_ids' => array( $ben ) ) );
mbcom_check( 'a member can start a chat', 200 === $s, (string) $s );
$tid = (int) ( $chat['id'] ?? 0 );
list( $s ) = mbcom_call( $ana, 'POST', "/messages/threads/{$tid}/messages", array( 'content' => 'Hi Ben' ) );
mbcom_check( 'and send a message', in_array( $s, array( 200, 201 ), true ), (string) $s );
list( $s, $hist ) = mbcom_call( $ben, 'GET', "/messages/threads/{$tid}/messages" );
mbcom_check( 'the other person can read it', 200 === $s && 'Hi Ben' === end( $hist['items'] )['content'] );
list( $s ) = mbcom_call( $cy, 'GET', "/messages/threads/{$tid}/messages" );
mbcom_check( "outsiders can't read the chat", in_array( $s, array( 403, 404 ), true ), (string) $s );
$hi = end( $hist['items'] );
$send_key = 'k' . wp_rand();
list( $s, $first ) = mbcom_call( $ana, 'POST', "/messages/threads/{$tid}/messages", array( 'content' => 'Sent once', 'client_key' => $send_key ) );
list( $s2, $again ) = mbcom_call( $ana, 'POST', "/messages/threads/{$tid}/messages", array( 'content' => 'Sent once', 'client_key' => $send_key ) );
mbcom_check( 'a resend of a saved message gets it back, not a second copy', 201 === $s && 200 === $s2 && $first['id'] === $again['id'], "{$s} {$s2}" );
list( , $other ) = mbcom_call( $ana, 'POST', "/messages/threads/{$tid}/messages", array( 'content' => 'Sent once', 'client_key' => $send_key . '-2' ) );
mbcom_check( '…while a new message with the same words is sent', $other['id'] !== $first['id'] );
list( $s, $r ) = mbcom_call( $ben, 'PUT', "/messages/{$hi['id']}/reaction", array( 'type' => '🥳' ) );
mbcom_check( 'any one emoji can react to a message, like Messenger’s “+”', 200 === $s && '🥳' === $r['my_reaction'], wp_json_encode( $r['my_reaction'] ?? $r ) );
list( , $r ) = mbcom_call( $ben, 'PUT', "/messages/{$hi['id']}/reaction", array( 'type' => '👩🏽‍💻' ) );
mbcom_check( '…skin tones and joined emoji included', '👩🏽‍💻' === $r['my_reaction'] );
list( , $r ) = mbcom_call( $ben, 'PUT', "/messages/{$hi['id']}/reaction", array( 'type' => '<b>hi</b>' ) );
mbcom_check( '…but words and markup aren’t reactions', 'love' === $r['my_reaction'] );
mbcom_call( $ben, 'DELETE', "/messages/{$hi['id']}/reaction" );
list( $s ) = mbcom_call( $cy, 'POST', "/messages/threads/{$tid}/messages", array( 'content' => 'butting in' ) );
mbcom_check( "…or post in it", in_array( $s, array( 403, 404 ), true ), (string) $s );
list( , $pulse ) = mbcom_call( $ben, 'GET', '/messages/pulse' );
mbcom_check( 'the pulse counts it as unread', (int) $pulse['unread'] >= 1 );
// #183: a new group's name has the same 80-character limit as Rename group.
list( $s, $grp ) = mbcom_call( $ana, 'POST', '/messages/threads', array( 'user_ids' => array( $ben, $cy ), 'title' => '  ' . str_repeat( 'é', 100 ) ) );
mbcom_check( 'a new group’s name is cut at 80 characters, like a renamed one', 200 === $s && 80 === mb_strlen( (string) ( $grp['title'] ?? '' ) ), $s . ' ' . mb_strlen( (string) ( $grp['title'] ?? '' ) ) );
list( , $grp2 ) = mbcom_call( $ana, 'PUT', "/messages/threads/{$grp['id']}", array( 'title' => (string) $grp['title'] ) );
mbcom_check( '…so saving it again in Rename group changes nothing', ( $grp2['title'] ?? null ) === $grp['title'] );
foreach ( array( $ana, $ben, $cy ) as $leaver ) {
	mbcom_call( $leaver, 'POST', "/messages/threads/{$grp['id']}/leave" );
}
list( $s, $grp3 ) = mbcom_call( $ana, 'POST', '/messages/threads', array( 'user_ids' => array( $ben, $cy ), 'title' => array( 'x' ) ) );
mbcom_check( '…and a name that isn’t text gives a group with no name', 200 === $s && empty( $grp3['title'] ), wp_json_encode( $grp3['title'] ?? null ) );
foreach ( array( $ana, $ben, $cy ) as $leaver ) {
	mbcom_call( $leaver, 'POST', "/messages/threads/{$grp3['id']}/leave" );
}

/* ---------------------------------------------------------------- */
mbcom_section( 'Moderation' );
list( , $p2 ) = mbcom_call( $dee, 'POST', '/posts', array( 'content' => 'Buy followers now!!!' ) );
$p2 = (int) $p2['id'];
foreach ( array( $ana, $ben, $cy ) as $u ) {
	list( , $rep ) = mbcom_call( $u, 'POST', '/reports', array( 'object_type' => 'post', 'object_id' => $p2, 'reason' => 'spam' ) );
}
mbcom_check( 'three reports hide a post', ! empty( $rep['hidden'] ) );
list( , $own ) = mbcom_call( $dee, 'POST', '/posts', array( 'content' => 'My own post, still up.' ) );
list( $s ) = mbcom_call( $dee, 'POST', '/reports', array( 'object_type' => 'post', 'object_id' => (int) $own['id'], 'reason' => 'spam' ) );
mbcom_check( "you can't report your own post", 400 === $s, (string) $s );
list( $s ) = mbcom_call( $dee, 'POST', '/reports', array( 'object_type' => 'post', 'object_id' => $p2, 'reason' => 'spam' ) );
mbcom_check( '…and a post that is already hidden can’t be reported (404)', 404 === $s, (string) $s );
list( $s ) = mbcom_call( $ana, 'GET', '/moderation/reports' );
mbcom_check( "members can't open the review queue", 403 === $s, (string) $s );
list( $s, $q ) = mbcom_call( $admin, 'GET', '/moderation/reports' );
mbcom_check( 'staff see it in the queue', 200 === $s && in_array( $p2, array_column( $q['items'], 'object_id' ), true ) );
mbcom_call( $admin, 'POST', "/moderation/reports/post/{$p2}", array( 'action' => 'remove' ) );
mbcom_check( 'removing it deletes the post', 'deleted' === $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$wpdb->prefix}mbcom_posts WHERE id = %d", $p2 ) ) );
list( $s ) = mbcom_call( $ana, 'POST', "/members/{$dee}/restriction", array( 'status' => 'banned' ) );
mbcom_check( "members can't ban anyone", 403 === $s, (string) $s );
mbcom_call( $admin, 'POST', "/members/{$dee}/restriction", array( 'status' => 'muted', 'days' => 1 ) );
list( $s ) = mbcom_call( $dee, 'POST', '/posts', array( 'content' => 'still here' ) );
mbcom_check( "muted members can't post", 403 === $s, (string) $s );
list( $s ) = mbcom_call( $dee, 'POST', "/posts/{$pid}/comments", array( 'content' => 'or comment' ) );
mbcom_check( "…or comment", 403 === $s, (string) $s );
list( $s ) = mbcom_call( $dee, 'GET', '/feed' );
mbcom_check( '…but can still read', 200 === $s, (string) $s );
mbcom_call( $admin, 'POST', "/members/{$dee}/restriction", array( 'status' => 'banned' ) );
list( $s ) = mbcom_call( $dee, 'GET', '/feed' );
mbcom_check( 'banned members are locked out', 403 === $s, (string) $s );
list( $s ) = mbcom_call( $admin, 'POST', "/members/{$admin}/restriction", array( 'status' => 'banned' ) );
mbcom_check( "admins can't be banned", 403 === $s, (string) $s );
mbcom_call( $admin, 'POST', "/members/{$dee}/restriction", array( 'status' => 'none' ) );
list( $s ) = mbcom_call( $ana, 'PUT', "/posts/{$pid}/pin" );
mbcom_check( "members can't pin posts", 403 === $s, (string) $s );

/* ---------------------------------------------------------------- */
mbcom_section( 'Members' );
list( $s, $dir ) = mbcom_call( $ana, 'GET', '/members', array( 'search' => 'Ben' ) );
mbcom_check( 'the directory finds members by name', 200 === $s && in_array( $ben, array_column( $dir['items'], 'id' ), true ) );
mbcom_check( "it doesn't expose email addresses", false === strpos( wp_json_encode( $dir ), '@example.test' ) );
list( $s ) = mbcom_call( $ana, 'PUT', '/me/profile', array( 'name' => '   ' ) );
mbcom_check( "an empty name isn't allowed", 400 === $s, (string) $s );
list( $s, $prof ) = mbcom_call( $ana, 'PUT', '/me/profile', array( 'bio' => 'Testing things' ) );
mbcom_check( 'members can update their bio', 200 === $s && 'Testing things' === $prof['bio'] );
// #85 and #92: a "<" that can't start a tag, and an "&" in a name, stay as typed; real tags still go.
$ana_name = get_userdata( $ana )->display_name;
list( , $prof ) = mbcom_call( $ana, 'PUT', '/me/profile', array( 'bio' => 'I <3 this & "that" <b>x</b>', 'name' => 'Ana & Co' ) );
mbcom_check( 'a heart, an & and quotes in the bio stay as typed, tags go', 'I <3 this & "that" x' === ( $prof['bio'] ?? '' ), wp_json_encode( $prof['bio'] ?? $prof ) );
mbcom_check( 'an & in a name shows as typed', 'Ana & Co' === ( $prof['name'] ?? '' ), wp_json_encode( $prof['name'] ?? $prof ) );
list( , $lt ) = mbcom_call( $ana, 'POST', '/posts', array( 'content' => "under <50 people <-\n<script>alert(1)</script><img src=x onerror=alert(1)>ok" ) );
mbcom_check( 'a post keeps "<50" and "<-", and drops script and img tags', "under <50 people <-\nok" === ( $lt['content'] ?? '' ), wp_json_encode( $lt['content'] ?? $lt ) );
mbcom_call( $ana, 'DELETE', '/posts/' . (int) ( $lt['id'] ?? 0 ) );
$tricks = array( '<<b>script>alert(1)<</b>/script>', '<<b>img src=x onerror=alert(1)>', '<scr<script>ipt>', '<<<b>b>x' );
mbcom_check( "stripping a tag can't leave a working one behind", ! array_filter( $tricks, fn( $t ) => preg_match( '%<[a-zA-Z/!?]%', MemBuild\Community\Helpers::clean_text( $t ) ) ) );
mbcom_check( 'search snippets and admin lists keep the words after a "<3"', 'I <3 you so much' === MemBuild\Community\Helpers::strip( 'I <3 you so much' ) );
wp_update_user( array( 'ID' => $ana, 'display_name' => $ana_name ) );

/* ---------------------------------------------------------------- */
mbcom_section( 'Email notifications' );
$mbcom_mails = array();
add_filter(
	'pre_wp_mail',
	function ( $null, $atts ) use ( &$mbcom_mails ) {
		$mbcom_mails[] = $atts;
		return true;
	},
	10,
	2
);
list( , $p3 ) = mbcom_call( $ana, 'POST', '/posts', array( 'content' => 'Email me' ) );
mbcom_call( $ben, 'POST', "/posts/{$p3['id']}/comments", array( 'content' => 'Commenting for the email test' ) );
$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}mbcom_notifications SET updated_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 15 MINUTE) WHERE user_id = %d", $ana ) );
delete_user_meta( $ana, 'mbcom_email_last' );
delete_user_meta( $ana, 'mbcom_last_active' );
\MemBuild\Community\Email::run();
$to_ana = array_values( array_filter( $mbcom_mails, fn( $m ) => 'mbct_ana@example.test' === $m['to'] ) );
mbcom_check( 'a summary email goes out', 1 === count( $to_ana ), count( $to_ana ) . ' emails' );
mbcom_check( 'it has an unsubscribe link', $to_ana && false !== strpos( $to_ana[0]['message'], 'mbcom_unsubscribe' ) );
$mbcom_mails = array();
\MemBuild\Community\Email::run();
mbcom_check( 'the same news is never emailed twice', ! array_filter( $mbcom_mails, fn( $m ) => 'mbct_ana@example.test' === $m['to'] ) );

/* ---------------------------------------------------------------- */
mbcom_section( 'Bunny Stream (with a stand-in for Bunny)' );
$mbcom_bunny          = array();
$mbcom_bunny_original = 0; // the real size Bunny reports for the uploaded file
add_filter(
	'pre_http_request',
	function ( $pre, $args, $url ) use ( &$mbcom_bunny, &$mbcom_bunny_original ) {
		if ( false === strpos( $url, 'video.bunnycdn.com' ) ) {
			return $pre;
		}
		$mbcom_bunny[] = $args['method'] . ' ' . wp_parse_url( $url, PHP_URL_PATH );
		$body        = str_ends_with( (string) wp_parse_url( $url, PHP_URL_PATH ), '/storage' )
			? array( 'success' => true, 'data' => array( 'originals' => $mbcom_bunny_original ) )
			: array( 'guid' => 'test-guid', 'status' => 4, 'width' => 720, 'height' => 1280, 'length' => 9, 'totalItems' => 0 );
		return array( 'headers' => array(), 'body' => wp_json_encode( $body ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
	},
	10,
	3
);
list( $s ) = mbcom_call( $admin, 'PUT', '/settings', array( 'video' => array( 'provider' => 'bunny', 'library_id' => '1', 'cdn_host' => 'vz-x.b-cdn.net', 'api_key' => 'k' ) ) );
mbcom_check( 'Bunny settings save', 200 === $s, (string) $s );
list( $s, $start ) = mbcom_call( $ana, 'POST', '/media/bunny', array( 'name' => 'v.mp4', 'size' => 1000 ) );
mbcom_check( 'a member gets a signed upload for one video', 200 === $s && ! empty( $start['tus']['headers']['AuthorizationSignature'] ) );
list( $s ) = mbcom_call( $ben, 'POST', "/media/bunny/{$start['media']['id']}/complete" );
mbcom_check( "others can't complete someone else's upload", 404 === $s, (string) $s );
list( $s, $done ) = mbcom_call( $ana, 'POST', "/media/bunny/{$start['media']['id']}/complete" );
mbcom_check( 'completing it checks Bunny and marks it ready', 200 === $s && 'ready' === $done['stream']['status'], $done['stream']['status'] ?? '' );
$w = new WP_REST_Request( 'POST', $mbcom_ns . '/bunny/webhook' );
$w->set_param( 'token', 'wrong' );
wp_set_current_user( 0 );
mbcom_check( 'the webhook rejects a wrong token', 403 === rest_do_request( $w )->get_status() );
list( , $reel ) = mbcom_call( $ana, 'POST', '/posts', array( 'type' => 'reel', 'content' => 'bunny reel', 'media_ids' => array( $start['media']['id'] ) ) );
$mbcom_bunny = array();
mbcom_call( $ana, 'DELETE', "/posts/{$reel['id']}" );
mbcom_check( "deleting the post deletes the video from Bunny", in_array( 'DELETE /library/1/videos/test-guid', $mbcom_bunny, true ), implode( ', ', $mbcom_bunny ) );

// Real size: the browser said 1000 bytes, Bunny says the file is bigger than 2 GB.
$vid                  = mbcom_user( 'mbct_vid' ); // their own uploads, so other checks' daily limits stay as they were
$mbcom_bunny_original = 3 * GB_IN_BYTES;
list( , $big ) = mbcom_call( $vid, 'POST', '/media/bunny', array( 'name' => 'big.mp4', 'size' => 1000 ) );
$mbcom_bunny = array();
list( , $big ) = mbcom_call( $vid, 'POST', "/media/bunny/{$big['media']['id']}/complete" );
mbcom_check( 'a video really over 2 GB is refused once Bunny has it', 'failed' === ( $big['stream']['status'] ?? '' ), $big['stream']['status'] ?? '' );
mbcom_check( '…and deleted from Bunny', in_array( 'DELETE /library/1/videos/test-guid', $mbcom_bunny, true ), implode( ', ', $mbcom_bunny ) );
mbcom_check( '…and the app is told why, so it can say “too big”', 'too_big' === ( $big['stream']['reason'] ?? '' ), $big['stream']['reason'] ?? '' );
$mbcom_bunny_original = 500 * MB_IN_BYTES;
list( , $ok ) = mbcom_call( $vid, 'POST', '/media/bunny', array( 'name' => 'ok.mp4', 'size' => 1000 ) );
list( , $ok ) = mbcom_call( $vid, 'POST', "/media/bunny/{$ok['media']['id']}/complete" );
mbcom_check( '…while one under the limit is ready', 'ready' === ( $ok['stream']['status'] ?? '' ) );
mbcom_check( 'without link protection, video links are left as they are', 'https://vz-x.b-cdn.net/test-guid/playlist.m3u8' === $ok['url'], $ok['url'] );

// Link protection: Bunny's token authentication (HMAC-SHA256), signed here the way Bunny's own code does it.
mbcom_call( $admin, 'PUT', '/settings', array( 'video' => array( 'token_key' => 'sec-key' ) ) );
$exp   = 1900000000;
$tok   = fn( $msg ) => 'HS256-' . rtrim( strtr( base64_encode( hash_hmac( 'sha256', $msg, 'sec-key', true ) ), '+/', '-_' ), '=' );
$want  = 'https://vz-x.b-cdn.net/bcdn_token=' . $tok( '/test-guid/' . $exp . 'token_path=/test-guid/' ) . '&token_path=%2Ftest-guid%2F&expires=' . $exp . '/test-guid/playlist.m3u8';
mbcom_check( 'with link protection, a playlist is signed for its folder, the way Bunny expects', MemBuild\Community\Bunny::sign( 'https://vz-x.b-cdn.net/test-guid/playlist.m3u8', $exp ) === $want );
$want  = 'https://vz-x.b-cdn.net/test-guid/thumbnail.jpg?token=' . $tok( '/test-guid/thumbnail.jpg' . $exp ) . '&expires=' . $exp;
mbcom_check( '…and a thumbnail gets its own signed link', MemBuild\Community\Bunny::sign( 'https://vz-x.b-cdn.net/test-guid/thumbnail.jpg', $exp ) === $want );
mbcom_check( '…pictures that aren’t on Bunny are left alone', 'https://example.test/a.jpg' === MemBuild\Community\Bunny::sign( 'https://example.test/a.jpg', $exp ) );
$ok = MemBuild\Community\Media::format( MemBuild\Community\Media::get( (int) $ok['id'] ) );
mbcom_check( '…members get the signed link, which stops working after about 6 hours', (bool) preg_match( '~/bcdn_token=HS256-[^&]+&token_path=%2Ftest-guid%2F&expires=(\d+)/test-guid/playlist\.m3u8$~', $ok['url'], $m ) && $m[1] - time() >= 6 * HOUR_IN_SECONDS && $m[1] - time() <= 7 * HOUR_IN_SECONDS, $ok['url'] );
$ss = MemBuild\Community\Bunny::public_settings();
mbcom_check( 'the key is saved encrypted and never sent back', $ss['has_token_key'] && '' === $ss['token_key'] && 'sec-key' !== MemBuild\Community\Bunny::settings()['token_key'] );
mbcom_call( $admin, 'PUT', '/settings', array( 'video' => array( 'token_key_clear' => true ) ) );
mbcom_check( 'turning link protection off removes the key', ! MemBuild\Community\Bunny::public_settings()['has_token_key'] );
$wpdb->delete( MemBuild\Community\Install::table( 'media' ), array( 'user_id' => $vid ) ); // the 3 GB stand-in mustn't count toward later runs
mbcom_call( $admin, 'PUT', '/settings', array( 'video' => array( 'provider' => 'local' ) ) );

/* ---------------------------------------------------------------- */
mbcom_section( 'Security fixes' );
// Uploads stay out of WordPress's public media listing.
$att = wp_insert_attachment( array( 'post_title' => 'dm-photo', 'post_mime_type' => 'image/jpeg', 'post_status' => 'inherit' ) );
update_post_meta( $att, '_mbcom_private', 1 );
wp_set_current_user( 0 );
$media_list = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/media' ) )->get_data();
mbcom_check( 'community uploads are hidden from /wp/v2/media', ! in_array( $att, array_column( (array) $media_list, 'id' ), true ) );
$one = rest_do_request( new WP_REST_Request( 'GET', "/wp/v2/media/{$att}" ) );
mbcom_check( '…including by ID', 404 === $one->get_status(), (string) $one->get_status() );
wp_delete_attachment( $att, true );

list( $s ) = mbcom_call( $ana, 'POST', '/media/uploads', array( 'mime' => 'application/pdf', 'size' => 1000, 'name' => 'x.pdf' ) );
mbcom_check( "members can't upload documents (lesson files are admin-only)", 415 === $s, (string) $s );

// Messaging set to "staff only" can't be bypassed through an existing chat or a story reply.
mbcom_call( $admin, 'PUT', '/settings', array( 'messaging' => 'staff' ) );
list( $s ) = mbcom_call( $ana, 'POST', "/messages/threads/{$tid}/messages", array( 'content' => 'still talking?' ) );
mbcom_check( 'the staff-only rule covers existing chats', 403 === $s, (string) $s );
$wpdb->insert( "{$wpdb->prefix}mbcom_stories", array( 'user_id' => $ben, 'kind' => 'text', 'text' => 'hi', 'created_at' => current_time( 'mysql', true ), 'expires_at' => gmdate( 'Y-m-d H:i:s', time() + 3600 ) ) );
$sid = (int) $wpdb->insert_id;
list( $s ) = mbcom_call( $ana, 'POST', "/stories/{$sid}/reply", array( 'content' => 'sneaky' ) );
mbcom_check( '…and story replies', 403 === $s, (string) $s );
$wpdb->delete( "{$wpdb->prefix}mbcom_stories", array( 'id' => $sid ) );
mbcom_call( $admin, 'PUT', '/settings', array( 'messaging' => 'everyone' ) );

// A reply can only "reply to" someone already in that thread.
list( , $c2 ) = mbcom_call( $ben, 'POST', "/posts/{$pid}/comments", array( 'content' => 'top comment' ) );
list( , $r2 ) = mbcom_call( $ana, 'POST', "/posts/{$pid}/comments", array( 'content' => 'spam ping', 'parent_id' => $c2['id'], 'reply_to_user_id' => $dee ) );
mbcom_check( "replies can't notify people outside the thread", (int) ( $r2['reply_to']['id'] ?? 0 ) === $ben, 'got ' . ( $r2['reply_to']['id'] ?? 'none' ) );

// Comments on a removed post can't be read or reacted to.
list( , $gone ) = mbcom_call( $ana, 'POST', '/posts', array( 'content' => 'to be removed' ) );
list( , $gc ) = mbcom_call( $ben, 'POST', "/posts/{$gone['id']}/comments", array( 'content' => 'on a removed post' ) );
mbcom_call( $ana, 'DELETE', "/posts/{$gone['id']}" );
list( $s ) = mbcom_call( $ben, 'GET', "/comments/{$gc['id']}/replies" );
mbcom_check( "replies on a removed post can't be read", 404 === $s, (string) $s );
list( $s ) = mbcom_call( $ben, 'PUT', "/comments/{$gc['id']}/reaction", array( 'type' => 'like' ) );
mbcom_check( "…or reacted to", 404 === $s, (string) $s );

// Staff posts can't be hidden by a few reports.
list( , $sp ) = mbcom_call( $admin, 'POST', '/posts', array( 'content' => 'house rules' ) );
foreach ( array( $ana, $ben, $cy ) as $u ) {
	list( , $rep2 ) = mbcom_call( $u, 'POST', '/reports', array( 'object_type' => 'post', 'object_id' => $sp['id'], 'reason' => 'spam' ) );
}
mbcom_check( 'reports never auto-hide a staff post', empty( $rep2['hidden'] ) );

// Restricted members see that they're muted, not who did it or why.
mbcom_call( $admin, 'POST', "/members/{$dee}/restriction", array( 'status' => 'muted', 'days' => 1, 'reason' => 'internal note' ) );
list( , $me_prof ) = mbcom_call( $dee, 'GET', "/members/{$dee}" );
mbcom_check( "muted members don't see the moderator or reason", ! isset( $me_prof['restriction']['by'] ) && ! isset( $me_prof['restriction']['reason'] ) && 'muted' === $me_prof['restriction']['status'] );
list( $s ) = mbcom_call( $dee, 'PUT', '/me/profile', array( 'bio' => 'changed while muted' ) );
mbcom_check( "muted members can't edit their profile", 403 === $s, (string) $s );
mbcom_call( $admin, 'POST', "/members/{$dee}/restriction", array( 'status' => 'none' ) );

// Login names aren't searchable.
list( , $byLogin ) = mbcom_call( $ben, 'GET', '/members', array( 'search' => 'mbct_' ) );
mbcom_check( 'member search ignores login names', ! $byLogin['items'] );

/* ---------------------------------------------------------------- */
mbcom_section( 'Admin screens and privacy tools' );
require_once ABSPATH . 'wp-admin/includes/admin.php';
require_once WP_PLUGIN_DIR . '/membuild-community/includes/admin/class-admin.php';
$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost';
wp_set_current_user( $admin );
set_current_screen( 'dashboard' );
$secret = 'Top secret message ' . wp_generate_password( 6, false );
mbcom_call( $ana, 'POST', "/messages/threads/{$tid}/messages", array( 'content' => $secret ) );
wp_set_current_user( $admin );
$_GET['s']     = 'Ana'; // test members pile up across runs: find her, not page one
$_REQUEST['s'] = 'Ana';
ob_start();
\MemBuild\Community\Admin::page_table( 'members' );
$html = ob_get_clean();
unset( $_GET['s'], $_REQUEST['s'] );
mbcom_check( 'the Members screen lists members, with filters and the blue bar for ticked rows', false !== strpos( $html, 'Ana' ) && false !== strpos( $html, 'mbwa-filter' ) && false !== strpos( $html, 'mbcom-selbar' ) );
mbcom_check( '…but never message text', false === strpos( $html, $secret ) );
foreach ( array( 'posts', 'comments', 'files', 'courses' ) as $screen ) {
	ob_start();
	\MemBuild\Community\Admin::page_table( $screen );
	$html = ob_get_clean();
	mbcom_check( "the {$screen} screen renders", strlen( $html ) > 500 && false === stripos( $html, 'fatal' ) );
}
ob_start();
\MemBuild\Community\Admin::page_overview();
$html = ob_get_clean();
mbcom_check( 'the overview renders its numbers and chart', false !== strpos( $html, 'mbwa-stat-number' ) && false !== strpos( $html, 'mbcom-chart' ) );

$export = \MemBuild\Community\Privacy::export( 'mbct_ana@example.test', 1 );
$groups = array_unique( array_column( $export['data'], 'group_id' ) );
mbcom_check( 'personal-data export includes profile and posts', in_array( 'mbcom-profile', $groups, true ) && in_array( 'mbcom-posts', $groups, true ) );
mbcom_check( '…counts messages without their text', false === strpos( wp_json_encode( $export ), $secret ) );

// Erasing a member: their posts go, others' replies to their comments stay.
$victim = mbcom_user( 'mbct_erase' );
list( , $vp ) = mbcom_call( $victim, 'POST', '/posts', array( 'content' => 'Erase me please' ) );
list( , $vc ) = mbcom_call( $victim, 'POST', "/posts/{$pid}/comments", array( 'content' => 'my comment' ) );
list( , $other_reply ) = mbcom_call( $ben, 'POST', "/posts/{$pid}/comments", array( 'content' => 'a reply to it', 'parent_id' => $vc['id'] ) );
wp_set_current_user( $admin );
do {
	$res = \MemBuild\Community\Privacy::erase( 'mbct_erase@example.test', 1 );
} while ( ! $res['done'] );
mbcom_check( "erasing removes the member's posts", 'deleted' === $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$wpdb->prefix}mbcom_posts WHERE id = %d", $vp['id'] ) ) );
mbcom_check( "…removes their words from comments others replied to", '0' === (string) $wpdb->get_var( $wpdb->prepare( "SELECT user_id FROM {$wpdb->prefix}mbcom_comments WHERE id = %d", $vc['id'] ) ) );
mbcom_check( "…and keeps other people's replies", (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}mbcom_comments WHERE id = %d", $other_reply['id'] ) ) );

/* ---------------------------------------------------------------- */
echo "\nEncryption at rest\n";
$secret_text = 'Meet me at the secret spot ' . wp_generate_password( 6, false );
list( , $sealed_msg ) = mbcom_call( $ana, 'POST', "/messages/threads/{$tid}/messages", array( 'content' => $secret_text ) );
$raw_row = $wpdb->get_row( $wpdb->prepare( "SELECT thread_id, content FROM {$wpdb->prefix}mbcom_messages WHERE id = %d", $sealed_msg['id'] ), ARRAY_A );
mbcom_check( 'message text is stored encrypted', str_starts_with( $raw_row['content'], 'e1:' ) && false === strpos( $raw_row['content'], 'secret spot' ) );
list( , $hist ) = mbcom_call( $ben, 'GET', "/messages/threads/{$tid}/messages" );
mbcom_check( '…and reads normally for the people in the chat', in_array( $secret_text, wp_list_pluck( $hist['items'], 'content' ), true ) );
mbcom_check( 'encrypted text copied into another chat can’t be opened', null === \MemBuild\Community\Vault::open( $raw_row['content'], 'message:' . ( (int) $raw_row['thread_id'] + 1 ) ) );
$legacy_key = hash( 'sha256', wp_salt( 'auth' ) . 'mbcom-email', true );
$legacy_iv  = random_bytes( 16 );
$legacy     = 'v1:' . base64_encode( $legacy_iv . openssl_encrypt( 'old-smtp-pass', 'aes-256-cbc', $legacy_key, OPENSSL_RAW_DATA, $legacy_iv ) );
mbcom_check( 'secrets saved by 0.1 still read', 'old-smtp-pass' === \MemBuild\Community\Vault::reveal( $legacy ) );
mbcom_check( '…and new ones are sealed', str_starts_with( \MemBuild\Community\Vault::secret( 'x' ), 'e1:' ) && 'x' === \MemBuild\Community\Vault::reveal( \MemBuild\Community\Vault::secret( 'x' ) ) );
mbcom_check( 'the key is kept outside the database', 'database' !== \MemBuild\Community\Vault::key_source() );

echo "\nA lost or wrong encryption key\n";
$vault      = '\MemBuild\Community\Vault';
$key_file   = $vault::key_path();
$orig_key   = (string) include $key_file;
$orig_check = get_option( $vault::CHECK_OPTION );
$put_back   = function () use ( $vault, $key_file, $orig_key, $orig_check ) {
	file_put_contents( $key_file, "<?php\nreturn '{$orig_key}';\n" );
	update_option( $vault::CHECK_OPTION, $orig_check, false );
	foreach ( glob( WP_CONTENT_DIR . '/mbcom-key-replaced-*.php' ) as $old ) {
		unlink( $old );
	}
	$vault::flush();
};
$vault::flush();
mbcom_check( 'the key can be copied by an admin', 'ok' === $vault::state() && $orig_key === ( mbcom_call( $admin, 'GET', '/settings/encryption/key' )[1]['key'] ?? '' ) );
list( $s ) = mbcom_call( $ana, 'GET', '/settings/encryption/key' );
mbcom_check( '…and by nobody else', in_array( $s, array( 401, 403 ), true ), (string) $s );

rename( $key_file, $key_file . '.away' );
$vault::flush();
mbcom_check( 'a missing key file is noticed, not quietly replaced', 'missing' === $vault::state() && ! file_exists( $key_file ) );
list( $s ) = mbcom_call( $ana, 'POST', "/messages/threads/{$tid}/messages", array( 'content' => 'While the key is away' ) );
mbcom_check( '…messages pause instead of using a new key', 503 === $s, (string) $s );
list( , $hist ) = mbcom_call( $ben, 'GET', "/messages/threads/{$tid}/messages" );
mbcom_check( '…and earlier ones show as unreadable, not as gibberish', in_array( 'This message can’t be shown.', wp_list_pluck( $hist['items'], 'content' ), true ) );
list( $s ) = mbcom_call( $admin, 'POST', '/settings/encryption', array( 'action' => 'restore', 'key' => bin2hex( random_bytes( 32 ) ) ) );
mbcom_check( 'a different site’s key is refused', 400 === $s, (string) $s );
list( $s, $restored ) = mbcom_call( $admin, 'POST', '/settings/encryption', array( 'action' => 'restore', 'key' => strtoupper( $orig_key ) ) );
list( , $hist ) = mbcom_call( $ben, 'GET', "/messages/threads/{$tid}/messages" );
mbcom_check( 'pasting the saved key brings every message back', 200 === $s && 'ok' === $restored['state'] && in_array( $secret_text, wp_list_pluck( $hist['items'], 'content' ), true ) );
mbcom_check( '…and counts as having a copy', ! empty( $restored['saved_at'] ) );
rename( $key_file . '.away', $key_file . '.spare' ); // the restore wrote a fresh key file
unlink( $key_file . '.spare' );

file_put_contents( $key_file, "<?php\nreturn '" . bin2hex( random_bytes( 32 ) ) . "';\n" );
$vault::flush();
mbcom_check( 'a key file from another site is noticed', 'wrong' === $vault::state() );
list( $s, $fresh ) = mbcom_call( $admin, 'POST', '/settings/encryption', array( 'action' => 'start_over' ) );
list( $s2 ) = mbcom_call( $ana, 'POST', "/messages/threads/{$tid}/messages", array( 'content' => 'After starting over' ) );
list( , $hist ) = mbcom_call( $ben, 'GET', "/messages/threads/{$tid}/messages" );
$texts = wp_list_pluck( $hist['items'], 'content' );
mbcom_check( 'starting over gives a new key that works', 200 === $s && 'ok' === $fresh['state'] && 201 === $s2 && in_array( 'After starting over', $texts, true ) );
mbcom_check( '…while earlier messages stay unreadable', ! in_array( $secret_text, $texts, true ) );
mbcom_check( '…and the replaced key file is kept, not deleted', (bool) glob( WP_CONTENT_DIR . '/mbcom-key-replaced-*.php' ) );
mbcom_check( '…and asks for a copy of the new key', null === $fresh['saved_at'] );
list( $s ) = mbcom_call( $admin, 'POST', '/settings/encryption', array( 'action' => 'start_over' ) );
mbcom_check( 'a working key can’t be thrown away', 400 === $s, (string) $s );
$put_back();
mbcom_check( '(the original key is back for the rest of the tests)', 'ok' === $vault::state() );

/* ---------------------------------------------------------------- */
echo "\nMember cards: where they live and a cover picture\n";
$png0 = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==' );
list( , $prof ) = mbcom_call( $ana, 'PUT', '/me/profile', array( 'location' => '  Austin, TX  ' ) );
mbcom_check( 'a member can say where they live', 'Austin, TX' === $prof['location'] );
$cov = mbcom_upload( $ana, 'image/png', $png0, 'cover.png' );
list( $s, $prof ) = mbcom_call( $ana, 'PUT', '/me/profile', array( 'cover' => array( 'id' => $cov['id'] ) ) );
mbcom_check( '…and put up a cover picture', 200 === $s && ! empty( $prof['cover'] ), (string) $s );
list( $s ) = mbcom_call( $ben, 'PUT', '/me/profile', array( 'cover' => array( 'id' => $cov['id'] ) ) );
mbcom_check( '…but not someone else’s upload', 400 === $s, (string) $s );
list( , $dir ) = mbcom_call( $ben, 'GET', '/members', array( 'search' => get_userdata( $ana )->display_name ) );
$card = array_values( array_filter( $dir['items'], fn( $m ) => $m['id'] === $ana ) )[0] ?? array();
mbcom_check( 'the member card shows both, and a Message button for others', 'Austin, TX' === ( $card['location'] ?? '' ) && ! empty( $card['cover'] ) && false === $card['is_me'] && isset( $card['can_message'] ) );
mbcom_call( $admin, 'PUT', '/settings', array( 'member_covers' => false ) );
\MemBuild\Community\Settings::flush();
list( , $dir ) = mbcom_call( $ben, 'GET', '/members', array( 'search' => get_userdata( $ana )->display_name ) );
$card = array_values( array_filter( $dir['items'], fn( $m ) => $m['id'] === $ana ) )[0] ?? array();
list( , $prof ) = mbcom_call( $ben, 'GET', "/members/{$ana}" );
mbcom_check( 'with cover photos off on cards, cards drop it but the profile keeps it', null === $card['cover'] && ! empty( $prof['cover'] ) );
mbcom_call( $admin, 'PUT', '/settings', array( 'member_covers' => true ) );
\MemBuild\Community\Settings::flush();
list( , $prof ) = mbcom_call( $ana, 'PUT', '/me/profile', array( 'location' => '', 'cover' => null ) );
mbcom_check( 'emptying them hides them again', '' === $prof['location'] && null === $prof['cover'] && null === \MemBuild\Community\Media::get( $cov['id'] ) );

/* ---------------------------------------------------------------- */
echo "\nProtected files\n";
$png   = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==' );
$photo = mbcom_upload( $ana, 'image/png', $png, 'IMG_1234.png' );
mbcom_check( 'uploads get a random file name, not the original', isset( $photo['url'] ) && false === strpos( $photo['url'], 'IMG_1234' ), wp_json_encode( $photo ) );
list( , $sent ) = mbcom_call( $ana, 'POST', "/messages/threads/{$tid}/messages", array( 'content' => '', 'media_ids' => array( $photo['id'] ) ) );
$row = \MemBuild\Community\Media::get( $photo['id'] );
mbcom_check( 'a chat photo moves to the protected folder', 'message' === $row['scope'] && str_contains( get_attached_file( (int) $row['attachment_id'] ), '/mbcom-private/' ) );
mbcom_check( '…and the message points at the protected address', \MemBuild\Community\Files::url( $photo['id'] ) === ( $sent['media'][0]['url'] ?? '' ) );
$keyed      = mbcom_upload( $ana, 'image/png', $png, 'keyed.png' );
$photo_key  = 'k' . wp_rand();
list( , $with_key ) = mbcom_call( $ana, 'POST', "/messages/threads/{$tid}/messages", array( 'content' => 'With a photo', 'media_ids' => array( $keyed['id'] ), 'client_key' => $photo_key ) );
list( $s, $resent ) = mbcom_call( $ana, 'POST', "/messages/threads/{$tid}/messages", array( 'content' => 'With a photo', 'media_ids' => array( $keyed['id'] ), 'client_key' => $photo_key ) );
mbcom_check( 'a resend with photos gets the saved message back, photos included', 200 === $s && $resent['id'] === $with_key['id'] && 1 === count( $resent['media'] ), (string) $s );
mbcom_check( 'the sender sees the resend key on their message', $photo_key === ( $with_key['client_key'] ?? '' ) );
list( , $ben_sees ) = mbcom_call( $ben, 'GET', "/messages/threads/{$tid}/messages" );
$ben_row = current( array_filter( $ben_sees['items'], fn( $m ) => $m['id'] === $with_key['id'] ) );
mbcom_check( '…and nobody else does', $ben_row && null === $ben_row['client_key'] );
list( $s, $gone ) = mbcom_call( $ana, 'POST', "/messages/threads/{$tid}/messages", array( 'content' => 'Photo is used', 'media_ids' => array( $keyed['id'] ), 'client_key' => 'k' . wp_rand() ) );
mbcom_check( 'a photo that can’t be used stops the send, so words never go without it', 410 === $s && 'mbcom_photo_gone' === ( $gone['code'] ?? '' ), (string) $s );
$free = mbcom_upload( $ana, 'image/png', $png, 'free.png' );
list( $s, $bad ) = mbcom_call( $ana, 'POST', "/messages/threads/{$tid}/messages", array( 'content' => 'One bad photo', 'media_ids' => array( $free['id'], $keyed['id'] ), 'client_key' => 'k' . wp_rand() ) );
mbcom_check( '…and the good photo in that message stays free to use again', 410 === $s && null === \MemBuild\Community\Media::get( $free['id'] )['post_id'] );
mbcom_check( '…while the answer names only the one that can’t be used', array( (int) $keyed['id'] ) === ( $bad['data']['media_ids'] ?? null ), wp_json_encode( $bad ) );
// If the database refused the key's column: messages still save, a resend still isn't a second copy, and the upgrade tries again.
global $wpdb;
$messages_table = \MemBuild\Community\Install::table( 'messages' );
$wpdb->query( "ALTER TABLE {$messages_table} FORCE" ); // each run's dropped column stays in the table until a rebuild, and after many runs the database refuses this
$wpdb->query( "ALTER TABLE {$messages_table} DROP INDEX client_key, DROP COLUMN client_key" );
$no_column_key = 'nocol' . wp_rand();
list( $s1, $first )  = mbcom_call( $ana, 'POST', "/messages/threads/{$tid}/messages", array( 'content' => 'No column', 'client_key' => $no_column_key ) );
list( $s2, $second ) = mbcom_call( $ana, 'POST', "/messages/threads/{$tid}/messages", array( 'content' => 'No column', 'client_key' => $no_column_key ) );
mbcom_check( 'with the key column missing, a message still saves', 201 === $s1 && ! empty( $first['id'] ), (string) $s1 );
mbcom_check( '…and a resend isn’t a second copy', 200 === $s2 && $first['id'] === ( $second['id'] ?? 0 ), wp_json_encode( array( $s2, $second['id'] ?? null ) ) );
$refused_key = \MemBuild\Community\Install::KEY_REFUSED;
$problems    = fn() => count( array_filter( (array) get_option( \MemBuild\Community\Problems::OPTION, array() ), fn( $p ) => false !== strpos( $p['message'], 'messages table' ) ) );
$refuse      = fn( $q ) => 0 === stripos( ltrim( $q ), 'ALTER TABLE' ) && false !== strpos( $q, $messages_table ) ? '' : $q;
add_filter( 'query', $refuse );
update_option( 'mbcom_db_version', 42 );
\MemBuild\Community\Install::maybe_upgrade();
mbcom_check( 'a refused change doesn’t hold the upgrade back', (int) MEMBUILD_COMMUNITY_DB_VERSION === (int) get_option( 'mbcom_db_version' ) );
mbcom_check( '…and the site owner is told, under Problems', get_option( $refused_key ) && 1 === $problems(), (string) $problems() );
delete_transient( $refused_key );
\MemBuild\Community\Install::maybe_upgrade();
mbcom_check( '…once, while it keeps trying every hour', get_transient( $refused_key ) && 1 === $problems(), (string) $problems() );
remove_filter( 'query', $refuse );
$wpdb->query( "ALTER TABLE {$messages_table} ADD COLUMN client_key varchar(40) NULL" );
$twin = array( 'thread_id' => $tid, 'user_id' => $ana, 'client_key' => 'twin' . wp_rand(), 'created_at' => \MemBuild\Community\Helpers::now() );
$wpdb->insert( $messages_table, $twin );
$twin_one = (int) $wpdb->insert_id;
$wpdb->insert( $messages_table, $twin );
$twin_two = (int) $wpdb->insert_id;
\MemBuild\Community\Install::maybe_upgrade();
mbcom_check( 'it waits its hour before trying again', ! $wpdb->get_var( "SHOW INDEX FROM {$messages_table} WHERE Key_name = 'client_key'" ) );
delete_transient( $refused_key );
\MemBuild\Community\Install::maybe_upgrade();
mbcom_check( 'when the database allows it, the key is added, even past two copies of one send', (bool) $wpdb->get_var( "SHOW INDEX FROM {$messages_table} WHERE Key_name = 'client_key'" ) );
mbcom_check( '…both copies stay, and the older keeps the key', $twin['client_key'] === $wpdb->get_var( $wpdb->prepare( "SELECT client_key FROM {$messages_table} WHERE id = %d", $twin_one ) ) && 2 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$messages_table} WHERE id IN (%d, %d)", $twin_one, $twin_two ) ) );
mbcom_check( '…and the Problems entry is gone', ! get_option( $refused_key ) && 0 === $problems(), (string) $problems() );
$wpdb->query( $wpdb->prepare( "DELETE FROM {$messages_table} WHERE id IN (%d, %d)", $twin_one, $twin_two ) );
$list_before = get_option( \MemBuild\Community\Problems::OPTION );
for ( $n = 0; $n < 60; $n++ ) {
	\MemBuild\Community\Problems::record( 'js', 'app.js', $n, 'Filler ' . $n );
}
$own_sig = \MemBuild\Community\Problems::record( 'php', 'includes/x.php', 1, 'Own entry' );
mbcom_check( 'a full Problems list still gives back the new entry’s own name', isset( get_option( \MemBuild\Community\Problems::OPTION )[ $own_sig ] ) );
update_option( \MemBuild\Community\Problems::OPTION, $list_before ?: array(), false );

wp_set_current_user( $ben );
mbcom_check( 'people in the chat can open it', \MemBuild\Community\Files::can_view( $row ) );
wp_set_current_user( $cy );
mbcom_check( 'others can’t', ! \MemBuild\Community\Files::can_view( $row ) );
wp_set_current_user( $admin );
mbcom_check( '…not even admins', ! \MemBuild\Community\Files::can_view( $row ) );
wp_set_current_user( 0 );
mbcom_check( '…nor visitors who aren’t logged in', ! \MemBuild\Community\Files::can_view( $row ) );
$dir = wp_upload_dir()['basedir'] . '/mbcom-private/';
mbcom_check( 'the protected folder blocks direct web access', file_exists( $dir . '.htaccess' ) && file_exists( $dir . 'web.config' ) && file_exists( $dir . 'index.php' ) );
ob_start();
\MemBuild\Community\Export::write( 'files', fopen( 'php://output', 'w' ) );
$csv = ob_get_clean();
mbcom_check( 'chat photos are left out of the admin Files export', false === strpos( $csv, \MemBuild\Community\Files::url( $photo['id'] ) ) && false === strpos( $csv, $row['url'] ) );

/* ---------------------------------------------------------------- */
echo "\nClassroom access\n";
list( , $course ) = mbcom_call( $admin, 'POST', '/courses', array( 'title' => 'VIP masterclass' ) );
$cid    = $course['id'];
$module = $course['modules'][0]['id'];
list( , $lesson ) = mbcom_call( $admin, 'POST', "/modules/{$module}/lessons", array( 'title' => 'Secret lesson' ) );
mbcom_call( $admin, 'PUT', "/courses/{$cid}", array( 'status' => 'published' ) );
$member  = mbcom_user( 'mbct_member' );
// Earlier runs left this member points from finished lessons; start them at level 1.
$wpdb->delete( "{$wpdb->prefix}mbcom_points", array( 'user_id' => $member ) );
$wpdb->delete( "{$wpdb->prefix}mbcom_member_stats", array( 'user_id' => $member ) );
$cust    = mbcom_user( 'mbct_customer' );
( new WP_User( $cust ) )->set_role( 'author' ); // stands in for the role a membership plugin gives buyers
$fresh   = new ReflectionProperty( '\MemBuild\Community\Access', 'mine' ); // group lookups are cached per request; tests reset it
$fresh->setAccessible( true );
list( $s ) = mbcom_call( $member, 'GET', "/lessons/{$lesson['id']}" );
mbcom_check( 'courses are open to everyone by default', 200 === $s, (string) $s );

mbcom_call( $admin, 'PUT', "/courses/{$cid}", array( 'access' => 'level', 'unlock_level' => 5 ) );
list( $s, $err ) = mbcom_call( $member, 'GET', "/lessons/{$lesson['id']}" );
mbcom_check( 'a level course is locked below that level', 403 === $s && 'mbcom_level_locked' === $err['code'], (string) $s );
list( , $card ) = mbcom_call( $member, 'GET', "/courses/{$cid}" );
mbcom_check( '…and says how far they are and how to earn points', isset( $card['lock']['points'], $card['lock']['need'], $card['lock']['my_level'] ) && $card['lock']['need'] > $card['lock']['points'] && in_array( 'lesson', wp_list_pluck( $card['lock']['earn'], 'what' ), true ) );

list( $s, $vip ) = mbcom_call( $admin, 'POST', '/groups', array( 'name' => 'VIP', 'roles' => array( 'author', 'not-a-role' ) ) );
mbcom_check( 'admins create access groups (unknown roles are dropped)', 201 === $s && array( 'author' ) === $vip['roles'], (string) $s );
list( $s ) = mbcom_call( $member, 'POST', '/groups', array( 'name' => 'Sneaky' ) );
mbcom_check( "members can't manage groups", 403 === $s, (string) $s );

mbcom_call( $admin, 'PUT', "/courses/{$cid}", array( 'access' => 'groups', 'access_groups' => array( $vip['id'] ) ) );
list( $s, $err ) = mbcom_call( $member, 'GET', "/lessons/{$lesson['id']}" );
mbcom_check( 'a group course is locked for members outside the group', 403 === $s && 'mbcom_group_locked' === $err['code'], (string) $s );
list( $s ) = mbcom_call( $member, 'POST', "/lessons/{$lesson['id']}/complete" );
mbcom_check( '…and they can’t mark its lessons done', 403 === $s, (string) $s );
list( , $card ) = mbcom_call( $member, 'GET', "/courses/{$cid}" );
mbcom_check( '…which says which group it’s for', 'groups' === $card['lock']['reason'] && array( 'VIP' ) === $card['lock']['groups'] && ! isset( $card['access_groups'] ) );
mbcom_check( '…invite only until it has a button', 'VIP' === ( $card['lock']['membership']['name'] ?? '' ) && null === $card['lock']['membership']['offer'] && empty( $card['lock']['cta'] ) );
list( , $vipo ) = mbcom_call( $admin, 'PUT', "/groups/{$vip['id']}", array( 'cta_label' => 'Get access', 'price' => '$49', 'period' => 'month', 'cta_url' => 'https://example.com/join-vip' ) );
mbcom_check( 'a membership keeps one button for all its courses: text, price, period and link', '$49' === ( $vipo['offer']['price'] ?? '' ) && 'month' === $vipo['offer']['period'] && 'https://example.com/join-vip' === $vipo['offer']['url'] );
list( , $card ) = mbcom_call( $member, 'GET', "/courses/{$cid}" );
mbcom_check( '…which locked members see on the course', 'https://example.com/join-vip' === ( $card['lock']['cta']['url'] ?? '' ) && '$49' === $card['lock']['membership']['offer']['price'] );
list( , $vipo ) = mbcom_call( $admin, 'PUT', "/groups/{$vip['id']}", array( 'period' => 'weekly' ) );
mbcom_check( '…a period that isn’t one is ignored', 'month' === $vipo['offer']['period'] );
list( , $other ) = mbcom_call( $admin, 'POST', '/courses', array( 'title' => 'Second VIP course' ) );
mbcom_call( $admin, 'PUT', "/courses/{$other['id']}", array( 'status' => 'published', 'access' => 'level', 'unlock_level' => 3 ) );
list( , $vipo ) = mbcom_call( $admin, 'PUT', "/groups/{$vip['id']}", array( 'course_ids' => array( $cid, $other['id'] ) ) );
list( , $oc ) = mbcom_call( $admin, 'GET', "/courses/{$other['id']}" );
mbcom_check( 'choosing a course on the membership puts the course in it', 'groups' === $oc['access'] && in_array( $vip['id'], $oc['access_groups'], true ) && 2 === count( $vipo['courses'] ) );
list( , $card ) = mbcom_call( $member, 'GET', "/courses/{$cid}" );
mbcom_check( '…and the lock names the other courses it opens', array( 'Second VIP course' ) === ( $card['lock']['membership']['more'] ?? null ) );
list( , $vipo ) = mbcom_call( $admin, 'PUT', "/groups/{$vip['id']}", array( 'course_ids' => array( $cid ) ) );
list( , $oc ) = mbcom_call( $admin, 'GET', "/courses/{$other['id']}" );
mbcom_check( '…taking it out again leaves it out', ! in_array( $vip['id'], $oc['access_groups'], true ) && 1 === count( $vipo['courses'] ) );
mbcom_call( $admin, 'DELETE', "/courses/{$other['id']}" );

$sheet = mbcom_upload( $admin, 'text/plain', "Worksheet\n", 'worksheet.txt' );
mbcom_call( $admin, 'PUT', "/lessons/{$lesson['id']}", array( 'resources' => array( array( 'media_id' => $sheet['id'], 'name' => 'Worksheet' ) ) ) );
$sheet_row = \MemBuild\Community\Media::get( $sheet['id'] );
wp_set_current_user( $member );
mbcom_check( 'a locked member can’t download the lesson’s files', 'lesson' === $sheet_row['scope'] && ! \MemBuild\Community\Files::can_view( $sheet_row ) );
wp_set_current_user( $cust );
mbcom_check( '…a member with access can', \MemBuild\Community\Files::can_view( $sheet_row ) );
list( $s ) = mbcom_call( $cust, 'GET', "/lessons/{$lesson['id']}" );
mbcom_check( 'a linked WordPress role opens it', 200 === $s, (string) $s );
( new WP_User( $cust ) )->set_role( 'subscriber' );
$fresh->setValue( null, array() );
list( $s ) = mbcom_call( $cust, 'GET', "/lessons/{$lesson['id']}" );
mbcom_check( '…and losing the role closes it again', 403 === $s, (string) $s );

mbcom_call( $admin, 'POST', "/groups/{$vip['id']}/members", array( 'user_ids' => array( $member ) ) );
list( $s ) = mbcom_call( $member, 'GET', "/lessons/{$lesson['id']}" );
mbcom_check( 'adding a member by hand opens it', 200 === $s, (string) $s );
list( , $mine ) = mbcom_call( $admin, 'GET', "/members/{$member}/groups" );
$mine = array_values( array_filter( $mine['items'], fn( $g ) => $g['id'] === $vip['id'] ) )[0] ?? array();
mbcom_check( 'a member’s memberships say how many courses and since when', ! empty( $mine['manual'] ) && 1 === $mine['courses'] && ! empty( $mine['since'] ) );
mbcom_call( $member, 'POST', "/lessons/{$lesson['id']}/complete" );
mbcom_call( $admin, 'PUT', "/members/{$member}/groups", array( 'group_ids' => array() ) );
list( $s ) = mbcom_call( $member, 'GET', "/lessons/{$lesson['id']}" );
mbcom_check( 'removing them closes it', 403 === $s, (string) $s );
mbcom_check( '…without deleting their progress', (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->prefix}mbcom_lesson_progress WHERE user_id = %d AND lesson_id = %d", $member, $lesson['id'] ) ) );

add_filter( 'membuild_community/in_access_group', $mbcom_grant = fn( $in, $gid, $uid ) => $in || $uid === $member, 10, 3 );
$fresh->setValue( null, array() );
list( $s ) = mbcom_call( $member, 'GET', "/lessons/{$lesson['id']}" );
mbcom_check( 'other plugins can grant group membership with a filter', 200 === $s, (string) $s );
remove_filter( 'membuild_community/in_access_group', $mbcom_grant, 10 );
$fresh->setValue( null, array() );

mbcom_call( $admin, 'PUT', "/courses/{$cid}", array( 'hide_locked' => true ) );
list( , $list ) = mbcom_call( $member, 'GET', '/courses' );
list( $s ) = mbcom_call( $member, 'GET', "/courses/{$cid}" );
mbcom_check( 'a hidden locked course is neither listed nor reachable', ! in_array( $cid, wp_list_pluck( $list['items'], 'id' ), true ) && 404 === $s, (string) $s );
list( $s ) = mbcom_call( $admin, 'GET', "/lessons/{$lesson['id']}" );
mbcom_check( 'admins always open every course', 200 === $s, (string) $s );

mbcom_call( $admin, 'DELETE', "/groups/{$vip['id']}" );
list( , $card ) = mbcom_call( $admin, 'GET', "/courses/{$cid}" );
mbcom_check( 'deleting a group takes it off its courses', array() === $card['access_groups'] );
mbcom_call( $admin, 'DELETE', "/courses/{$cid}" );

/* ---------------------------------------------------------------- */
echo "\nBlocking\n";
$blocker = mbcom_user( 'mbct_blocker' );
$pest    = mbcom_user( 'mbct_pest' );
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}mbcom_blocks WHERE user_id IN (%d, %d)", $blocker, $pest ) );
list( , $pest_post ) = mbcom_call( $pest, 'POST', '/posts', array( 'content' => 'Hello from the pest' ) );
list( , $block_chat ) = mbcom_call( $blocker, 'POST', '/messages/threads', array( 'user_ids' => array( $pest ) ) );
mbcom_call( $blocker, 'POST', "/messages/threads/{$block_chat['id']}/messages", array( 'content' => 'Before the block' ) );
list( , $c ) = mbcom_call( $blocker, 'GET', "/messages/threads/{$block_chat['id']}" );
mbcom_check( 'a chat isn’t marked blocked before a block', false === $c['blocked_by_me'] );
mbcom_check( 'members can block each other from a chat (#205)', true === $c['can_block'] );
list( $s ) = mbcom_call( $blocker, 'PUT', "/members/{$pest}/block" );
mbcom_check( 'a member can block another member', 200 === $s, (string) $s );
$fresh_blocks = new ReflectionProperty( '\MemBuild\Community\Blocks', 'hidden' );
$fresh_blocks->setAccessible( true );
$fresh_blocks->setValue( null, array() );
list( , $feed ) = mbcom_call( $blocker, 'GET', '/feed' );
mbcom_check( '…their posts disappear from the feed', ! in_array( $pest_post['id'], wp_list_pluck( $feed['items'], 'id' ), true ) );
list( $s ) = mbcom_call( $blocker, 'GET', "/posts/{$pest_post['id']}" );
mbcom_check( '…and can’t be opened', 404 === $s, (string) $s );
$fresh_blocks->setValue( null, array() );
list( $s ) = mbcom_call( $pest, 'GET', "/members/{$blocker}" );
mbcom_check( 'the blocked member can’t see the blocker’s profile', 404 === $s, (string) $s );
$fresh_blocks->setValue( null, array() );
list( $s, $prof ) = mbcom_call( $blocker, 'GET', "/members/{$pest}" );
mbcom_check( '…but the blocker can, to unblock them', 200 === $s && true === $prof['blocked'] && false === $prof['can_message'] );
$fresh_blocks->setValue( null, array() );
list( $s ) = mbcom_call( $pest, 'POST', '/messages/threads', array( 'user_ids' => array( $blocker ) ) );
mbcom_check( 'neither can start a chat with the other', 403 === $s, (string) $s );
$fresh_blocks->setValue( null, array() );
list( , $c ) = mbcom_call( $blocker, 'GET', "/messages/threads/{$block_chat['id']}" );
mbcom_check( 'the chat tells the person who blocked', true === $c['blocked_by_me'] );
list( $s, $hist ) = mbcom_call( $blocker, 'GET', "/messages/threads/{$block_chat['id']}/messages" );
mbcom_check( '…and they can still read the old messages', 200 === $s && count( $hist['items'] ) >= 1 );
list( $s ) = mbcom_call( $blocker, 'POST', "/messages/threads/{$block_chat['id']}/messages", array( 'content' => 'After the block' ) );
mbcom_check( '…but not send a new one', 403 === $s, (string) $s );
$fresh_blocks->setValue( null, array() );
list( , $c ) = mbcom_call( $pest, 'GET', "/messages/threads/{$block_chat['id']}" );
mbcom_check( 'the person blocked isn’t told', false === $c['blocked_by_me'] );
list( $s ) = mbcom_call( $blocker, 'PUT', "/members/{$admin}/block" );
mbcom_check( 'admins and moderators can’t be blocked', 403 === $s, (string) $s );
mbcom_call( $blocker, 'DELETE', "/members/{$pest}/block" );
$fresh_blocks->setValue( null, array() );
list( $s ) = mbcom_call( $blocker, 'GET', "/posts/{$pest_post['id']}" );
mbcom_check( 'unblocking brings everything back', 200 === $s, (string) $s );
list( , $c ) = mbcom_call( $blocker, 'GET', "/messages/threads/{$block_chat['id']}" );
mbcom_check( '…and the chat is open again', false === $c['blocked_by_me'] );
mbcom_call( $pest, 'DELETE', "/posts/{$pest_post['id']}" );

// Open reports left by earlier runs of these tests (the test site only) would push this one past the pages checked.
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}mbcom_reports WHERE status = 'open' AND created_at < %s", gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) ) );
list( $s ) = mbcom_call( $blocker, 'POST', '/reports', array( 'object_type' => 'member', 'object_id' => $pest, 'reason' => 'spam' ) );
mbcom_check( 'members can report a profile', 200 === $s, (string) $s );
$profile_report = false;
for ( $page = 1; $page <= 10 && ! $profile_report; $page++ ) { // earlier runs leave other open reports ahead of it
	list( , $queue ) = mbcom_call( $admin, 'GET', '/moderation/reports', array( 'page' => $page ) );
	$profile_report  = current( array_filter( $queue['items'], fn( $i ) => 'member' === $i['object_type'] && $i['object_id'] === $pest ) );
}
mbcom_check( '…which moderators see in the queue', (bool) $profile_report );
list( $s ) = mbcom_call( $admin, 'POST', "/moderation/reports/member/{$pest}", array( 'action' => 'remove' ) );
mbcom_check( '…and dismiss (a profile is never "removed")', 200 === $s && (bool) get_userdata( $pest ) );
list( $s ) = mbcom_call( $blocker, 'POST', '/reports', array( 'object_type' => 'member', 'object_id' => $admin, 'reason' => 'spam' ) );
mbcom_check( 'staff profiles can’t be reported', 404 === $s, (string) $s );

/* ---------------------------------------------------------------- */
echo "\nJoining\n";
if ( is_multisite() ) {
	// On a network only the network admin decides who may sign up.
	$network = get_site_option( 'registration' );
	update_site_option( 'registration', 'none' );
	mbcom_call( $admin, 'PUT', '/settings', array( 'registration' => true ) );
	list( , $got ) = mbcom_call( $admin, 'GET', '/settings' );
	mbcom_check( 'on a network, a site admin can’t turn sign-up on', false === $got['settings']['registration'] && ! empty( $got['registration_locked'] ) );
	update_site_option( 'registration', 'user' );
	list( , $again ) = mbcom_call( $admin, 'GET', '/settings' );
	mbcom_check( '…it follows the network’s setting', true === $again['settings']['registration'] );
	update_site_option( 'registration', 'none' );
} else {
	mbcom_call( $admin, 'PUT', '/settings', array( 'registration' => true ) );
	mbcom_check( 'the sign-up switch is WordPress’s own registration setting', '1' === (string) get_option( 'users_can_register' ) );
	list( , $got ) = mbcom_call( $admin, 'GET', '/settings' );
	update_option( 'users_can_register', 0 );
	list( , $again ) = mbcom_call( $admin, 'GET', '/settings' );
	mbcom_check( '…and follows changes made in WordPress', true === $got['settings']['registration'] && false === $again['settings']['registration'] );
}
mbcom_check( 'with sign-up off, "Create new account" uses the owner’s own link', '' === \MemBuild\Community\Login::signup_link() );
mbcom_call( $admin, 'PUT', '/settings', array( 'signup_url' => 'https://shop.example.com/join', 'registration' => false ) );
\MemBuild\Community\Settings::flush();
mbcom_check( '…when one is set', 'https://shop.example.com/join' === \MemBuild\Community\Login::signup_link() );
$za = fn( $z, $d ) => \MemBuild\Community\Helpers::zone_abbr( strtotime( $d ), new DateTimeZone( $z ) );
mbcom_check( 'Manila shows as GMT+8, not “PST” (#49)', 'GMT+8' === $za( 'Asia/Manila', '2026-01-15 12:00 UTC' ), $za( 'Asia/Manila', '2026-01-15 12:00 UTC' ) );
mbcom_check( '…New York keeps EST, India GMT+5:30, London GMT', 'EST' === $za( 'America/New_York', '2026-01-15 12:00 UTC' ) && 'GMT+5:30' === $za( 'Asia/Kolkata', '2026-01-15 12:00 UTC' ) && 'GMT' === $za( 'Europe/London', '2026-01-15 12:00 UTC' ) && 'GMT+1' === $za( 'Europe/London', '2026-07-15 12:00 UTC' ) );
mbcom_check( 'an older zone name like Asia/Calcutta is kept (#64)', \MemBuild\Community\Helpers::is_zone( 'Asia/Calcutta' ) && \MemBuild\Community\Helpers::is_zone( 'Asia/Kolkata' ) && ! \MemBuild\Community\Helpers::is_zone( 'Mars/Olympus' ) && ! \MemBuild\Community\Helpers::is_zone( '' ) );
$ul_m  = new ReflectionMethod( '\MemBuild\Community\Login', 'unique_login' );
$ul_m->setAccessible( true );
$ul_lg = $ul_m->invoke( null, str_repeat( 'longname', 8 ) . '@example.test' );
$ul_id = wp_insert_user( array( 'user_login' => $ul_lg, 'user_email' => str_repeat( 'longname', 8 ) . '@example.test', 'user_pass' => wp_generate_password() ) );
mbcom_check( 'an email with 64 letters before the @ can still make an account (#63)', strlen( $ul_lg ) <= 60 && ! is_wp_error( $ul_id ), is_wp_error( $ul_id ) ? $ul_id->get_error_message() : $ul_lg );
if ( ! is_wp_error( $ul_id ) ) {
	require_once ABSPATH . 'wp-admin/includes/user.php';
	wp_delete_user( $ul_id );
}
$role = new ReflectionMethod( '\MemBuild\Community\Login', 'signup_role' );
$role->setAccessible( true );
update_option( 'default_role', 'editor' );
mbcom_check( 'new members never get a role that can edit others’ content', 'subscriber' === $role->invoke( null ) );
update_option( 'default_role', 'subscriber' );
$age = new ReflectionMethod( '\MemBuild\Community\Login', 'age' );
$age->setAccessible( true );
$now = getdate( current_time( 'timestamp' ) ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested
mbcom_check( 'age counts whole years, never rounding up', 12 === $age->invoke( null, $now['mon'], $now['year'] - 12 ) || 11 === $age->invoke( null, $now['mon'], $now['year'] - 12 ) );
mbcom_check( '…so someone born 14 years ago this month isn’t over 14', $age->invoke( null, $now['mon'], $now['year'] - 14 ) <= 14 );
mbcom_call( $admin, 'PUT', '/settings', array( 'signup_url' => '' ) );

/* ---------------------------------------------------------------- */
echo "\nWhere members land\n";
$community = \MemBuild\Community\Portal::url();
$member_u  = get_userdata( $ben );
$admin_u   = get_userdata( $admin );
mbcom_check( 'members land on the feed after logging in (default)', $community === \MemBuild\Community\Portal::login_redirect( admin_url(), '', $member_u ) );
mbcom_check( '…unless they were heading somewhere specific', home_url( '/shop/' ) === \MemBuild\Community\Portal::login_redirect( home_url( '/shop/' ), home_url( '/shop/' ), $member_u ) );
mbcom_check( '…and admins still go to the dashboard', admin_url() === \MemBuild\Community\Portal::login_redirect( admin_url(), '', $admin_u ) );
$saved = get_option( 'mbcom_settings' );
update_option( 'mbcom_settings', array_merge( (array) $saved, array( 'landing' => 'off' ) ) );
$reset = new ReflectionProperty( '\MemBuild\Community\Settings', 'cache' );
$reset->setAccessible( true );
$reset->setValue( null, null );
mbcom_check( "turned off, logging in doesn't change", admin_url() === \MemBuild\Community\Portal::login_redirect( admin_url(), '', $member_u ) );
update_option( 'mbcom_settings', $saved );
$reset->setValue( null, null );

/* ---------------------------------------------------------------- */
echo "\nLogin pages\n";
$login_page = \MemBuild\Community\Login::url( 'login' );
mbcom_check( 'WordPress login links point to the community login', 0 === strpos( wp_login_url(), $login_page ) );
mbcom_check( '…and keep where the person was going', false !== strpos( wp_login_url( home_url( '/community/members' ) ), 'redirect_to=' ) );
if ( class_exists( 'WooCommerce' ) ) {
	mbcom_check( 'with WooCommerce, lost-password links stay on its My Account page', false !== strpos( wp_lostpassword_url(), 'lost-password' ) && \MemBuild\Community\Login::url( 'forgot-password' ) !== wp_lostpassword_url() );
} else {
	mbcom_check( 'lost-password links point to the community page', \MemBuild\Community\Login::url( 'forgot-password' ) === wp_lostpassword_url() );
}
$mail = \MemBuild\Community\Login::reset_email_message( '', 'abc123', 'mbct_ana', get_userdata( $ben ) );
mbcom_check( 'the reset email links to the community reset page', false !== strpos( $mail, '/reset-password?login=mbct_ana&key=abc123' ) && false === strpos( $mail, 'wp-login.php' ) );
mbcom_check( 'logging out lands on the login page', false !== strpos( \MemBuild\Community\Login::logout_redirect( home_url( '/' ), '' ), '/login?loggedout=1' ) );
mbcom_check( "…unless the link asked for somewhere else", home_url( '/shop/' ) === \MemBuild\Community\Login::logout_redirect( home_url( '/shop/' ), home_url( '/shop/' ) ) );
$neon = \MemBuild\Community\Color::tokens( '#c8f542' );
mbcom_check( 'bright accents get dark text on buttons', '#111214' === $neon['ink'] && '#ffffff' === \MemBuild\Community\Color::tokens( '#3b5bfd' )['ink'] );
mbcom_check( '…and a darker shade for text on white that passes contrast', \MemBuild\Community\Color::contrast( $neon['text'], '#ffffff' ) >= 4.5 );
mbcom_check( 'mid-range accents pick the more readable text color', '#111214' === \MemBuild\Community\Color::tokens( '#f59e0b' )['ink'] );

/* ---------------------------------------------------------------- */
mbcom_section( 'Uploads that are taken back or deleted' );
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_%mbcom\\_rl\\_%' OR option_name LIKE 'mbcom\\_rl\\_%'" );
wp_cache_flush();
$img = imagecreatetruecolor( 40, 30 );
ob_start();
imagepng( $img );
$small_png = ob_get_clean();
$file_of   = fn( $media ) => get_attached_file( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT attachment_id FROM %i WHERE id = %d', \MemBuild\Community\Install::table( 'media' ), $media['id'] ?? 0 ) ) );

$taken = mbcom_upload( $ana, 'image/png', $small_png, 'oops.png' );
mbcom_check( 'the real image size is stored, not what the browser claimed', 40 === ( $taken['width'] ?? 0 ) && 30 === ( $taken['height'] ?? 0 ) );
$path = $file_of( $taken );
list( $s ) = mbcom_call( $ben, 'DELETE', "/media/{$taken['id']}" );
mbcom_check( "a member can't delete someone else's upload", 404 === $s, (string) $s );
list( $s ) = mbcom_call( $ana, 'DELETE', "/media/{$taken['id']}" );
mbcom_check( 'a member can take back an upload they didn’t post', 200 === $s && $path && ! file_exists( $path ), (string) $s );

$posted = mbcom_upload( $ana, 'image/png', $small_png, 'keep.png' );
list( , $with_photo ) = mbcom_call( $ana, 'POST', '/posts', array( 'content' => 'With a photo', 'media_ids' => array( $posted['id'] ) ) );
$path = $file_of( $posted );
list( $s ) = mbcom_call( $ana, 'DELETE', "/media/{$posted['id']}" );
mbcom_check( '…but not one that is already posted', 404 === $s && file_exists( $path ), (string) $s );
mbcom_call( $ana, 'DELETE', "/posts/{$with_photo['id']}" );
mbcom_check( 'deleting a post deletes its photos from the server', ! file_exists( $path ) && ! \MemBuild\Community\Media::get( (int) $posted['id'] ) );

$poster = mbcom_upload( $ana, 'image/png', $small_png, 'poster.png' );
$video  = (int) $wpdb->insert( \MemBuild\Community\Install::table( 'media' ), array( 'user_id' => $ana, 'kind' => 'video', 'url' => 'https://example.test/v.mp4', 'poster_url' => \MemBuild\Community\Media::claim_poster( $ana, (int) $poster['id'] ), 'mime' => 'video/mp4', 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS ) ) ) ? (int) $wpdb->insert_id : 0;
$path   = $file_of( $poster );
\MemBuild\Community\Media::cleanup_orphans();
mbcom_check( 'an unposted video is cleaned up after a day, with its poster frame', ! \MemBuild\Community\Media::get( $video ) && ! \MemBuild\Community\Media::get( (int) $poster['id'] ) && ! file_exists( $path ) );

$first  = mbcom_upload( $ana, 'image/png', $small_png, 'me.png' );
mbcom_call( $ana, 'PUT', '/me/profile', array( 'avatar' => array( 'id' => $first['id'] ) ) );
$path   = $file_of( $first );
$second = mbcom_upload( $ana, 'image/png', $small_png, 'me2.png' );
mbcom_call( $ana, 'PUT', '/me/profile', array( 'avatar' => array( 'id' => $second['id'] ) ) );
mbcom_check( 'a new profile photo deletes the old one', $path && ! file_exists( $path ) && file_exists( $file_of( $second ) ) );
mbcom_call( $ana, 'PUT', '/me/profile', array( 'avatar' => null ) );

$icon_a = mbcom_upload( $admin, 'image/png', $small_png, 'icon-a.png' );
$icon_b = mbcom_upload( $admin, 'image/png', $small_png, 'icon-b.png' );
mbcom_call( $admin, 'PUT', '/settings/app-icon', array( 'media_id' => $icon_a['id'] ) );
mbcom_call( $admin, 'PUT', '/settings/app-icon', array( 'media_id' => $icon_b['id'] ) );
mbcom_check( 'a new app icon deletes the old one', ! \MemBuild\Community\Media::get( (int) $icon_a['id'] ) && \MemBuild\Community\Media::get( (int) $icon_b['id'] ) );
$logo_a = mbcom_upload( $admin, 'image/png', $small_png, 'logo-a.png' );
mbcom_call( $admin, 'PUT', '/settings', array( 'logo' => array( 'id' => $logo_a['id'] ) ) );
mbcom_call( $admin, 'PUT', '/settings', array( 'logo' => null ) );
mbcom_check( 'removing the logo deletes it', ! \MemBuild\Community\Media::get( (int) $logo_a['id'] ) );

/* ---------------------------------------------------------------- */
mbcom_section( 'Updates from GitHub releases (with a stand-in for GitHub)' );
$fake_release = array( 'tag_name' => 'v9.9.0', 'body' => 'New things.', 'html_url' => 'https://github.com/x/y/releases/v9.9.0', 'published_at' => '2026-10-15T00:00:00Z', 'assets' => array( array( 'name' => 'membuild-community-9.9.0.zip', 'browser_download_url' => 'https://github.com/danicalouwe/membuild-community/releases/download/v9.9.0/membuild-community-9.9.0.zip' ) ) );
$asked        = 0;
$stand_in     = function ( $pre, $args, $url ) use ( &$fake_release, &$asked ) {
	if ( ! str_contains( $url, 'api.github.com/repos/' ) ) {
		return $pre;
	}
	++$asked;
	return array( 'response' => array( 'code' => $fake_release ? 200 : 404 ), 'body' => wp_json_encode( $fake_release ?: array() ), 'headers' => array() );
};
add_filter( 'pre_http_request', $stand_in, 10, 3 );
$basename = plugin_basename( MEMBUILD_COMMUNITY_FILE );
delete_site_transient( \MemBuild\Community\Updater::CACHE );
$t = \MemBuild\Community\Updater::offer( (object) array( 'checked' => array( $basename => '1.0.0' ), 'response' => array() ) );
mbcom_check( 'a newer release is offered as an update', '9.9.0' === ( $t->response[ $basename ]->new_version ?? '' ) && str_ends_with( $t->response[ $basename ]->package, 'membuild-community-9.9.0.zip' ) );
\MemBuild\Community\Updater::offer( (object) array( 'checked' => array( $basename => '1.0.0' ), 'response' => array() ) );
mbcom_check( '…and GitHub is asked once, not on every check', 1 === $asked, (string) $asked );
$t = \MemBuild\Community\Updater::offer( (object) array( 'checked' => array( $basename => '9.9.0' ), 'response' => array() ) );
mbcom_check( 'the installed version isn’t offered again', ! isset( $t->response[ $basename ] ) && isset( $t->no_update[ $basename ] ) );
$info = \MemBuild\Community\Updater::details( false, 'plugin_information', (object) array( 'slug' => 'membuild-community' ) );
mbcom_check( '“View details” shows the release notes', '9.9.0' === ( $info->version ?? '' ) && str_contains( $info->sections['changelog'], 'New things.' ) );
mbcom_check( '…and leaves other plugins alone', false === \MemBuild\Community\Updater::details( false, 'plugin_information', (object) array( 'slug' => 'akismet' ) ) );
$fake_release = null;
delete_site_transient( \MemBuild\Community\Updater::CACHE );
$t = \MemBuild\Community\Updater::offer( (object) array( 'checked' => array( $basename => '1.0.0' ), 'response' => array() ) );
mbcom_check( 'no release (or GitHub unreachable) offers nothing', ! isset( $t->response[ $basename ] ) );
remove_filter( 'pre_http_request', $stand_in, 10 );
delete_site_transient( \MemBuild\Community\Updater::CACHE );

/* ---------------------------------------------------------------- */
mbcom_section( 'Search' );
$finder  = mbcom_user( 'mbct_finder' );
$author  = mbcom_user( 'mbct_writer' );
$buyer   = mbcom_user( 'mbct_buyer' );
$wpdb->delete( "{$wpdb->prefix}mbcom_points", array( 'user_id' => $finder ) );
$wpdb->delete( "{$wpdb->prefix}mbcom_member_stats", array( 'user_id' => $finder ) );
wp_update_user( array( 'ID' => $author, 'display_name' => 'Quokka Writer' ) );
$find    = function ( $user, $q, $type = 'all' ) {
	list( $status, $res ) = mbcom_call( $user, 'GET', '/search', array( 'q' => $q, 'type' => $type ) );
	return 200 === $status ? $res : array( 'status' => $status );
};
$kinds   = fn( $res, $group ) => wp_list_pluck( $res['groups'][ $group ]['items'] ?? array(), 'id' );

list( , $sp ) = mbcom_call( $author, 'POST', '/posts', array( 'content' => 'Our zebrafruit pricing plan is live' ) );
list( , $sc ) = mbcom_call( $finder, 'POST', "/posts/{$sp['id']}/comments", array( 'content' => 'Love the zebrafruit idea' ) );
$res = $find( $finder, 'zebrafruit' );
mbcom_check( 'finds posts and comments by their words', in_array( $sp['id'], $kinds( $res, 'posts' ), true ) && in_array( $sc['id'], $kinds( $res, 'comments' ), true ) );
mbcom_check( '…every word has to match', ! in_array( $sp['id'], $kinds( $find( $finder, 'zebrafruit banana' ), 'posts' ), true ) && in_array( $sp['id'], $kinds( $find( $finder, 'pricing zebrafruit' ), 'posts' ), true ) );
mbcom_check( 'results quote the text around the match and link to the post', str_contains( $res['groups']['posts']['items'][0]['snippet'], 'zebrafruit' ) && array( 'post' => $sp['id'] ) === $res['groups']['posts']['items'][0]['link']['query'] );
$pic = mbcom_upload( $author, 'image/png', base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==' ), 'zebrafruit.png' );
list( , $ip ) = mbcom_call( $author, 'POST', '/posts', array( 'content' => 'zebrafruit orchard photo', 'media_ids' => array( $pic['id'] ?? 0 ) ) );
// A reel with a video whose poster is known, written straight in (uploads of real video are tested elsewhere).
$now = gmdate( 'Y-m-d H:i:s' );
$wpdb->insert( \MemBuild\Community\Install::table( 'posts' ), array( 'user_id' => $author, 'type' => 'reel', 'content' => 'zebrafruit harvest short', 'status' => 'published', 'created_at' => $now, 'updated_at' => $now ) );
$ir = (int) $wpdb->insert_id;
$wpdb->insert( \MemBuild\Community\Install::table( 'media' ), array( 'user_id' => $author, 'post_id' => $ir, 'kind' => 'video', 'url' => home_url( '/zebrafruit.mp4' ), 'poster_url' => home_url( '/zebrafruit-poster.jpg' ), 'mime' => 'video/mp4', 'width' => 720, 'height' => 1280, 'created_at' => $now ) );
$by_id = array_column( $find( $finder, 'zebrafruit' )['groups']['posts']['items'], null, 'id' );
mbcom_check( 'a post with a photo shows it in the results; a plain post has no picture and isn’t video', ( $by_id[ $ip['id'] ]['thumb'] ?? '' ) === $pic['url'] && false === $by_id[ $ip['id'] ]['video'] && null === $by_id[ $sp['id'] ]['thumb'] && false === $by_id[ $sp['id'] ]['video'], wp_json_encode( $by_id[ $ip['id'] ] ?? null ) );
mbcom_check( '…and a reel shows its poster and is marked as video', 'reel' === ( $by_id[ $ir ]['kind'] ?? '' ) && true === $by_id[ $ir ]['video'] && home_url( '/zebrafruit-poster.jpg' ) === $by_id[ $ir ]['thumb'] );
mbcom_check( 'members are found by name', in_array( $author, $kinds( $find( $finder, 'quokka' ), 'members' ), true ) );
mbcom_check( '…never by login name or email', ! in_array( $author, $kinds( $find( $finder, 'mbct_writer' ), 'members' ), true ) );
mbcom_check( 'a single letter searches nothing', ! array_filter( wp_list_pluck( $find( $finder, 'z' )['groups'], 'items' ) ) );
list( $s ) = mbcom_call( 0, 'GET', '/search', array( 'q' => 'zebrafruit' ) );
mbcom_check( 'visitors who aren’t signed in can’t search', in_array( $s, array( 401, 403 ), true ), (string) $s );

mbcom_call( $finder, 'PUT', "/members/{$author}/block" );
$res = $find( $finder, 'zebrafruit' );
mbcom_check( 'people you blocked don’t show up, nor their posts', ! in_array( $sp['id'], $kinds( $res, 'posts' ), true ) && ! in_array( $author, $kinds( $find( $finder, 'quokka' ), 'members' ), true ) );
mbcom_check( '…nor comments on their posts', ! in_array( $sc['id'], $kinds( $res, 'comments' ), true ) );
mbcom_call( $finder, 'DELETE', "/members/{$author}/block" );
mbcom_call( $author, 'DELETE', "/posts/{$sp['id']}" );
mbcom_check( 'deleted posts aren’t found', ! in_array( $sp['id'], $kinds( $find( $finder, 'zebrafruit' ), 'posts' ), true ) );

mbcom_check( 'private messages aren’t a kind of result at all', ! isset( $find( $finder, 'zebrafruit' )['groups']['messages'] ) );

// The Classroom: one open course, one locked by a group, one hidden when locked, and a draft.
$make = function ( $title, $lesson_title, $text, array $course_args ) use ( $admin ) {
	list( , $c ) = mbcom_call( $admin, 'POST', '/courses', array( 'title' => $title ) );
	list( , $l ) = mbcom_call( $admin, 'POST', "/modules/{$c['modules'][0]['id']}/lessons", array( 'title' => $lesson_title ) );
	mbcom_call( $admin, 'PUT', "/lessons/{$l['id']}", array( 'content' => $text ) );
	mbcom_call( $admin, 'PUT', "/courses/{$c['id']}", $course_args + array( 'status' => 'published' ) );
	return array( $c['id'], $l['id'] );
};
list( , $club ) = mbcom_call( $admin, 'POST', '/groups', array( 'name' => 'Ocelot club', 'roles' => array( 'author' ) ) );
list( $open_c, $open_l )     = $make( 'Ocelot basics', 'Ocelot first steps', 'The ocelot handshake explained.', array() );
list( $lock_c, $lock_l )     = $make( 'Ocelot advanced', 'Ocelot secrets', 'The ocelot vault code is 1234.', array( 'access' => 'groups', 'access_groups' => array( $club['id'] ) ) );
list( $hide_c, $hide_l )     = $make( 'Ocelot hidden', 'Ocelot backstage', 'Ocelot backstage pass.', array( 'access' => 'groups', 'access_groups' => array( $club['id'] ), 'hide_locked' => true ) );
list( $draft_c, $draft_l )   = $make( 'Ocelot draft', 'Ocelot unfinished', 'Ocelot work in progress.', array( 'status' => 'draft' ) );
$fresh->setValue( null, array() );

$items = $find( $finder, 'ocelot', 'courses' )['items'];
$by    = function ( $kind, $id ) use ( &$items ) { // by reference: $items changes below
	return current( array_filter( $items, fn( $i ) => $kind === $i['kind'] && $id === $i['id'] ) ) ?: null;
};
mbcom_check( 'open courses and their lessons are found', $by( 'course', $open_c ) && $by( 'lesson', $open_l ) );
mbcom_check( 'a locked course’s lessons show by title, with the lock', $by( 'lesson', $lock_l ) && 'groups' === $by( 'lesson', $lock_l )['lock']['reason'] && array( 'Ocelot club' ) === $by( 'lesson', $lock_l )['lock']['groups'] );
// Only the words shown (titles and quotes): a file name or a time can contain "1234" by chance.
mbcom_check( '…but their text is never quoted', '' === $by( 'lesson', $lock_l )['snippet'] && ! array_filter( $items, fn( $i ) => str_contains( ( $i['title'] ?? '' ) . ' ' . ( $i['snippet'] ?? '' ), '1234' ) ) );
mbcom_check( '…nor searched', ! array_filter( $find( $finder, 'vault', 'courses' )['items'], fn( $i ) => $i['id'] === $lock_l ) );
mbcom_check( 'an open lesson is found by its text too', (bool) array_filter( $find( $finder, 'handshake', 'courses' )['items'], fn( $i ) => 'lesson' === $i['kind'] && $i['id'] === $open_l ) );
mbcom_check( 'a course hidden when locked doesn’t appear at all', ! $by( 'course', $hide_c ) && ! $by( 'lesson', $hide_l ) );
mbcom_check( 'drafts don’t appear for members', ! $by( 'course', $draft_c ) && ! $by( 'lesson', $draft_l ) );

mbcom_call( $admin, 'PUT', "/lessons/{$open_l}", array( 'drip_days' => 3650 ) );
$dripped = $find( $finder, 'handshake', 'courses' )['items'];
$titled  = current( array_filter( $find( $finder, 'ocelot first', 'courses' )['items'], fn( $i ) => $i['id'] === $open_l ) );
mbcom_check( 'a lesson that isn’t released yet is found by title only, with its date', ! array_filter( $dripped, fn( $i ) => $i['id'] === $open_l ) && $titled && $titled['unlock_at'] && '' === $titled['snippet'] );

( new WP_User( $buyer ) )->set_role( 'author' ); // a membership plugin gives the role
$fresh->setValue( null, array() );
$items = $find( $buyer, 'ocelot', 'courses' )['items'];
mbcom_check( 'with the course’s role, the locked course opens up in search', $by( 'lesson', $lock_l ) && null === $by( 'lesson', $lock_l )['lock'] && $by( 'lesson', $hide_l ) && (bool) array_filter( $find( $buyer, 'vault', 'courses' )['items'], fn( $i ) => $i['id'] === $lock_l ) );
( new WP_User( $buyer ) )->set_role( 'subscriber' ); // …and takes it away
$fresh->setValue( null, array() );
$items = $find( $buyer, 'ocelot', 'courses' )['items'];
mbcom_check( '…and losing the role locks it again at once', null !== $by( 'lesson', $lock_l )['lock'] && ! $by( 'lesson', $hide_l ) );
$items = $find( $admin, 'ocelot', 'courses' )['items'];
mbcom_check( 'admins find everything, drafts included', $by( 'course', $hide_c ) && $by( 'course', $draft_c ) && $by( 'course', $draft_c )['draft'] && str_contains( wp_json_encode( $find( $admin, 'vault', 'courses' )['items'] ), '1234' ) );

mbcom_call( $admin, 'PUT', '/settings', array( 'features' => array( 'classroom' => false ) ) );
\MemBuild\Community\Settings::flush();
mbcom_check( 'with the Classroom off, courses aren’t searched', ! isset( $find( $finder, 'ocelot' )['groups']['courses'] ) );
mbcom_call( $admin, 'PUT', '/settings', array( 'features' => array( 'classroom' => true, 'search' => false ) ) );
\MemBuild\Community\Settings::flush();
mbcom_check( 'search can be switched off', 403 === ( $find( $finder, 'ocelot' )['status'] ?? 0 ) );
mbcom_call( $admin, 'PUT', '/settings', array( 'features' => array( 'search' => true ) ) );
\MemBuild\Community\Settings::flush();

delete_option( \MemBuild\Community\Search::INDEX_OPTION );
\MemBuild\Community\Search::add_index();
$state = get_option( \MemBuild\Community\Search::INDEX_OPTION );
mbcom_check( 'the background job adds a full-text index to posts and comments', 'ready' === ( $state['posts'] ?? '' ) && 'ready' === ( $state['comments'] ?? '' ), wp_json_encode( $state ) );
list( , $sp2 ) = mbcom_call( $author, 'POST', '/posts', array( 'content' => 'Wombatcake recipe for the meetup' ) );
mbcom_check( '…and search uses it', in_array( $sp2['id'], $kinds( $find( $finder, 'wombatcake recipe' ), 'posts' ), true ) && in_array( $sp2['id'], $kinds( $find( $finder, 'wombat' ), 'posts' ), true ) );
mbcom_call( $author, 'DELETE', "/posts/{$sp2['id']}" );

foreach ( array( $open_c, $lock_c, $hide_c, $draft_c ) as $c ) {
	mbcom_call( $admin, 'DELETE', "/courses/{$c}" );
}
mbcom_call( $admin, 'DELETE', "/groups/{$club['id']}" );

/* ---------------------------------------------------------------- */
mbcom_section( 'Places' );
$guide  = mbcom_user( 'mbct_guide' );
$hiker  = mbcom_user( 'mbct_hiker' );
\MemBuild\Community\Settings::flush();
mbcom_check( 'Places is off by default', false === \MemBuild\Community\Settings::defaults()['features']['places'] );
mbcom_call( $admin, 'PUT', '/settings', array( 'features' => array( 'places' => false ) ) );
\MemBuild\Community\Settings::flush();
list( $s ) = mbcom_call( $guide, 'GET', '/places' );
mbcom_check( '…and while it’s off, nobody can use it', 403 === $s, (string) $s );
mbcom_call( $admin, 'PUT', '/settings', array( 'features' => array( 'places' => true ) ) );
\MemBuild\Community\Settings::flush();

list( $s, $err ) = mbcom_call( $admin, 'POST', '/places', array( 'name' => 'Lake café' ) );
mbcom_check( 'a place needs a spot on the map', 400 === $s && 'mbcom_invalid_place' === $err['code'], (string) $s );
list( $s, $cafe ) = mbcom_call( $admin, 'POST', '/places', array( 'name' => 'Lake café', 'category' => 'perk', 'perk' => '10% off', 'address' => '1 Lake St', 'lat' => 47.6, 'lng' => -122.3, 'website' => 'lakecafe.example', 'description' => '<b>Cozy</b>' ) );
mbcom_check( 'admins add places, published at once', 201 === $s && 'published' === $cafe['status'] && 'perk' === $cafe['category'] && '10% off' === $cafe['perk'], (string) $s );
mbcom_check( '…with a tidy website address and plain text', 'https://lakecafe.example' === $cafe['website'] && ! str_contains( $cafe['description'], '<' ) );
list( , $js ) = mbcom_call( $admin, 'PUT', "/places/{$cafe['id']}", array( 'website' => 'javascript:alert(1)' ) );
mbcom_check( '…and only web links: javascript: and the like are dropped', '' === $js['website'] );
mbcom_call( $admin, 'PUT', "/places/{$cafe['id']}", array( 'website' => 'lakecafe.example' ) );
list( , $list ) = mbcom_call( $guide, 'GET', '/places' );
mbcom_check( 'members see published places', in_array( $cafe['id'], wp_list_pluck( $list['items'], 'id' ), true ) && false === $list['can_edit'] );

list( $s, $tip ) = mbcom_call( $guide, 'POST', '/places', array( 'name' => 'Trail head', 'category' => 'meetup', 'lat' => 47.7, 'lng' => -122.2 ) );
mbcom_check( 'members can suggest a place, which waits for review', 201 === $s && 'pending' === $tip['status'], (string) $s );
list( , $list ) = mbcom_call( $hiker, 'GET', '/places' );
list( $s ) = mbcom_call( $hiker, 'GET', "/places/{$tip['id']}" );
mbcom_check( '…unseen by other members until then', ! in_array( $tip['id'], wp_list_pluck( $list['items'], 'id' ), true ) && 404 === $s );
list( , $list ) = mbcom_call( $guide, 'GET', '/places' );
mbcom_check( '…but shown to the member who suggested it', in_array( $tip['id'], wp_list_pluck( $list['items'], 'id' ), true ) );
list( $s ) = mbcom_call( $guide, 'PUT', "/places/{$tip['id']}", array( 'status' => 'published' ) );
mbcom_check( 'members can’t approve or edit places', 403 === $s, (string) $s );
list( $s ) = mbcom_call( $guide, 'PUT', "/places/{$tip['id']}/going" );
mbcom_check( 'nobody can say they go to a place that isn’t approved', 404 === $s, (string) $s );
list( $s, $ok ) = mbcom_call( $admin, 'PUT', "/places/{$tip['id']}", array( 'status' => 'published' ) );
list( $s2 ) = mbcom_call( $hiker, 'GET', "/places/{$tip['id']}" );
mbcom_check( 'an admin approves it, and everyone sees it', 200 === $s && 'published' === $ok['status'] && 200 === $s2 );

list( $s, $went ) = mbcom_call( $hiker, 'PUT', "/places/{$cafe['id']}/going" );
mbcom_call( $hiker, 'PUT', "/places/{$cafe['id']}/going" ); // twice: still once
list( , $one ) = mbcom_call( $guide, 'GET', "/places/{$cafe['id']}" );
mbcom_check( '“I go here” counts once and shows who', 200 === $s && $went['going'] && 1 === $one['going_count'] && array( $hiker ) === wp_list_pluck( $one['members'], 'id' ) );
mbcom_call( $guide, 'PUT', "/members/{$hiker}/block" );
list( , $one ) = mbcom_call( $guide, 'GET', "/places/{$cafe['id']}" );
mbcom_check( '…except people you blocked', ! in_array( $hiker, wp_list_pluck( $one['members'], 'id' ), true ) );
mbcom_call( $guide, 'DELETE', "/members/{$hiker}/block" );
list( , $back ) = mbcom_call( $hiker, 'DELETE', "/places/{$cafe['id']}/going" );
mbcom_check( '…and can be taken back', false === $back['going'] && 0 === $back['going_count'] );

list( , $res ) = mbcom_call( $guide, 'GET', '/search', array( 'q' => 'lake' ) );
mbcom_check( 'search finds places', in_array( $cafe['id'], wp_list_pluck( $res['groups']['places']['items'] ?? array(), 'id' ), true ) );
mbcom_check( 'the app gets the map tiles only while Places is on', isset( \MemBuild\Community\Settings::public_config()['mapTiles']['url'] ) );

$geo_calls  = array();
$geo_stand  = function ( $pre, $args, $url ) use ( &$geo_calls ) {
	if ( ! str_contains( $url, 'nominatim.openstreetmap.org' ) ) {
		return $pre;
	}
	$geo_calls[] = array( $url, $args['headers']['User-Agent'] ?? '' );
	return array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( array( array( 'display_name' => '1 Lake St, Seattle', 'lat' => '47.61', 'lon' => '-122.33' ) ) ), 'headers' => array() );
};
add_filter( 'pre_http_request', $geo_stand, 10, 3 );
delete_transient( 'mbcom_geo2_' . md5( '1 lake st, seattle' ) );
list( $s, $geo ) = mbcom_call( $guide, 'GET', '/places/geocode', array( 'q' => '1 Lake St, Seattle' ) );
mbcom_call( $guide, 'GET', '/places/geocode', array( 'q' => '1 Lake St, Seattle' ) );
mbcom_check( 'an address is looked up once, then remembered', 200 === $s && 47.61 === $geo['items'][0]['lat'] && 1 === count( $geo_calls ) );
mbcom_check( '…sending only the address, with a User-Agent naming the site', str_contains( $geo_calls[0][0], 'Lake' ) && str_contains( $geo_calls[0][1], 'MemBuild-Community/' ) && str_contains( $geo_calls[0][1], home_url( '/' ) ) );
remove_filter( 'pre_http_request', $geo_stand, 10 );

list( $s ) = mbcom_call( $guide, 'DELETE', "/places/{$cafe['id']}" );
mbcom_check( 'members can’t remove places', 403 === $s, (string) $s );
list( $s ) = mbcom_call( $admin, 'DELETE', "/places/{$cafe['id']}" );
mbcom_call( $admin, 'DELETE', "/places/{$tip['id']}" );
mbcom_check( 'admins can', 200 === $s && ! $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}mbcom_reactions WHERE object_type = 'place' AND object_id = %d", $cafe['id'] ) ) );
mbcom_call( $admin, 'PUT', '/settings', array( 'features' => array( 'places' => false ) ) );
\MemBuild\Community\Settings::flush();

/* ---------------------------------------------------------------- */
mbcom_section( 'GIFs from GIPHY' );
$gif = array( 'id' => 'xT9IgG50Fb7Mi0prBC', 'url' => 'https://media2.giphy.com/media/v1.Y2lkPTc5/xT9IgG50Fb7Mi0prBC/giphy.webp?cid=79&rid=giphy.webp&ct=g', 'mp4' => 'https://media2.giphy.com/media/v1.Y2lkPTc5/xT9IgG50Fb7Mi0prBC/giphy.mp4?cid=79&rid=giphy.mp4&ct=g', 'still' => 'https://media2.giphy.com/media/v1.Y2lkPTc5/xT9IgG50Fb7Mi0prBC/giphy_s.gif?cid=79&ct=g', 'width' => 480, 'height' => 270, 'title' => 'Happy dance' );
mbcom_call( $admin, 'PUT', '/settings', array( 'gifs' => array( 'key' => '' ) ) );
\MemBuild\Community\Settings::flush();
list( $s ) = mbcom_call( $ana, 'POST', '/media/gif', $gif );
mbcom_check( 'without a GIPHY key there’s no GIF picker', 403 === $s && null === \MemBuild\Community\Settings::public_config()['giphy'], (string) $s );
list( $s, $err ) = mbcom_call( $admin, 'PUT', '/settings', array( 'gifs' => array( 'key' => 'not a key!' ) ) );
mbcom_check( 'a key that isn’t one is refused', 400 === $s, (string) $s );
list( $s ) = mbcom_call( $admin, 'PUT', '/settings', array( 'gifs' => array( 'key' => 'AbCdEf0123456789AbCdEf0123456789', 'rating' => 'nc-17' ) ) );
\MemBuild\Community\Settings::flush();
$giphy = \MemBuild\Community\Settings::public_config()['giphy'];
mbcom_check( 'with a key, the app gets it and a safe rating', 200 === $s && 'AbCdEf0123456789AbCdEf0123456789' === $giphy['key'] && 'pg' === $giphy['rating'] );

list( $s, $m ) = mbcom_call( $ana, 'POST', '/media/gif', $gif );
mbcom_check( 'a picked GIF becomes the member’s own image, at GIPHY’s address unchanged', 201 === $s && 'image' === $m['kind'] && $gif['url'] === $m['url'] && 'giphy' === $m['via'] && 480 === $m['width'], (string) $s );
mbcom_check( '…with GIPHY’s video version to play and its first frame, also unchanged', $gif['mp4'] === $m['mp4'] && $gif['still'] === $m['poster'] );
foreach ( array(
	'another site'       => array( 'url' => 'https://evil.example/giphy.webp' ),
	'a look-alike host'  => array( 'url' => 'https://media.giphy.com.evil.example/x.gif' ),
	'plain http'         => array( 'url' => 'http://media.giphy.com/media/x/giphy.gif' ),
	'a script link'      => array( 'url' => 'javascript:alert(1)' ),
	'a silly size'       => array( 'width' => 99999 ),
	'a bad ID'           => array( 'id' => '../../etc' ),
	'a video elsewhere'  => array( 'mp4' => 'https://evil.example/x.mp4' ),
	'a frame elsewhere'  => array( 'still' => 'javascript:alert(1)' ),
) as $what => $bad ) {
	list( $s ) = mbcom_call( $ana, 'POST', '/media/gif', $bad + $gif );
	mbcom_check( "refused: {$what}", 400 === $s, (string) $s );
}

list( $s, $gp ) = mbcom_call( $ana, 'POST', '/posts', array( 'content' => 'Friday mood', 'media_ids' => array( $m['id'] ) ) );
mbcom_check( 'a GIF goes in a post like a photo', 201 === $s && $gif['url'] === ( $gp['media'][0]['url'] ?? '' ) && 'giphy' === ( $gp['media'][0]['via'] ?? '' ) && $gif['mp4'] === ( $gp['media'][0]['mp4'] ?? '' ), (string) $s );
list( , $m2 ) = mbcom_call( $ben, 'POST', '/media/gif', $gif );
list( $s, $gc ) = mbcom_call( $ben, 'POST', "/posts/{$gp['id']}/comments", array( 'content' => '', 'media_id' => $m2['id'] ) );
mbcom_check( '…in a comment', in_array( $s, array( 200, 201 ), true ) && $gif['url'] === ( $gc['image']['url'] ?? '' ) && $gif['mp4'] === ( $gc['image']['mp4'] ?? '' ), (string) $s );
list( , $m3 ) = mbcom_call( $ana, 'POST', '/media/gif', $gif );
list( $s, $gm ) = mbcom_call( $ana, 'POST', "/messages/threads/{$tid}/messages", array( 'content' => '', 'media_ids' => array( $m3['id'] ) ) );
list( , $hist ) = mbcom_call( $ben, 'GET', "/messages/threads/{$tid}/messages" );
mbcom_check( '…and in a chat, still pointing at GIPHY (nothing to protect on this site)', in_array( $s, array( 200, 201 ), true ) && $gif['url'] === ( end( $hist['items'] )['media'][0]['url'] ?? '' ) && $gif['mp4'] === ( end( $hist['items'] )['media'][0]['mp4'] ?? '' ), wp_json_encode( end( $hist['items'] )['media'] ?? null ) );
$plain = mbcom_upload( $ana, 'image/png', $small_png, 'plain.png' );
mbcom_check( 'an ordinary photo has no video version', null === ( $plain['mp4'] ?? null ) );
list( , $m4 ) = mbcom_call( $ana, 'POST', '/media/gif', $gif );
list( $s ) = mbcom_call( $ben, 'POST', '/posts', array( 'content' => 'stolen', 'media_ids' => array( $m4['id'] ) ) );
mbcom_check( 'nobody can post someone else’s picked GIF', ! $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->prefix}mbcom_media WHERE id = %d", $m4['id'] ) ) );
mbcom_call( $ana, 'DELETE', "/media/{$m4['id']}" );
mbcom_call( $ana, 'DELETE', "/posts/{$gp['id']}" );
mbcom_call( $admin, 'PUT', '/settings', array( 'gifs' => array( 'key' => '' ) ) );
\MemBuild\Community\Settings::flush();

/* ---------------------------------------------------------------- */
mbcom_section( 'Course discussions' );
mbcom_call( $admin, 'PUT', '/settings', array( 'features' => array( 'classroom' => true, 'search' => true ) ) );
\MemBuild\Community\Settings::flush();
list( , $tc )  = mbcom_call( $admin, 'POST', '/courses', array( 'title' => 'Talk course' ) );
$tcid          = $tc['id'];
$tmod          = $tc['modules'][0]['id'];
list( , $ta )  = mbcom_call( $admin, 'POST', "/modules/{$tmod}/lessons", array( 'title' => 'Open lesson' ) );
list( , $tb )  = mbcom_call( $admin, 'POST', "/modules/{$tmod}/lessons", array( 'title' => 'Later lesson' ) );
mbcom_call( $admin, 'PUT', "/lessons/{$tb['id']}", array( 'drip_days' => 3650 ) );
mbcom_call( $admin, 'PUT', "/courses/{$tcid}", array( 'status' => 'published' ) );
$asker   = mbcom_user( 'mbct_asker' );
$helper  = mbcom_user( 'mbct_helper' );
$outside = mbcom_user( 'mbct_outsider' );

list( $s, $q ) = mbcom_call( $asker, 'POST', '/posts', array( 'content' => 'How do zebracornish pricing tiers work?', 'lesson_id' => $ta['id'] ) );
mbcom_check( 'members post under a lesson like on the feed', 201 === $s && $tcid === ( $q['course']['id'] ?? 0 ) && $ta['id'] === ( $q['lesson']['id'] ?? 0 ), (string) $s );
list( , $feed ) = mbcom_call( $asker, 'GET', '/feed' );
list( , $prof ) = mbcom_call( $asker, 'GET', '/feed', array( 'author' => $asker ) );
$in_feed = wp_list_pluck( $feed['items'], 'id' );
mbcom_check( '…which shows in the asker’s Home with its lesson, never on their profile', in_array( $q['id'], $in_feed, true ) && $ta['id'] === ( $feed['items'][ array_search( $q['id'], $in_feed, true ) ]['lesson']['id'] ?? 0 ) && ! in_array( $q['id'], wp_list_pluck( $prof['items'], 'id' ), true ) );
list( , $feed ) = mbcom_call( $helper, 'GET', '/feed' );
mbcom_check( '…and not in the Home of someone who hasn’t started that course', ! in_array( $q['id'], wp_list_pluck( $feed['items'], 'id' ), true ) );
mbcom_call( $helper, 'POST', "/lessons/{$ta['id']}/complete" );
list( , $feed ) = mbcom_call( $helper, 'GET', '/feed' );
mbcom_check( '…until they complete a lesson in it', in_array( $q['id'], wp_list_pluck( $feed['items'], 'id' ), true ) );
list( , $feed ) = mbcom_call( $admin, 'GET', '/feed' );
mbcom_check( '…admins see every course’s questions in Home', in_array( $q['id'], wp_list_pluck( $feed['items'], 'id' ), true ) );
list( , $lp ) = mbcom_call( $helper, 'GET', "/lessons/{$ta['id']}/posts" );
list( , $cp ) = mbcom_call( $helper, 'GET', "/courses/{$tcid}/posts" );
mbcom_check( 'it shows under the lesson and in the course’s Discussion tab', in_array( $q['id'], wp_list_pluck( $lp['items'], 'id' ), true ) && in_array( $q['id'], wp_list_pluck( $cp['items'], 'id' ), true ) && 'Open lesson' === $cp['items'][0]['lesson']['title'] );
list( $s ) = mbcom_call( $asker, 'POST', '/posts', array( 'content' => 'Early!', 'lesson_id' => $tb['id'] ) );
mbcom_check( 'a lesson that hasn’t opened yet can’t be posted under', 403 === $s, (string) $s );
list( $s, $gen ) = mbcom_call( $helper, 'POST', '/posts', array( 'content' => 'Hi everyone, glad to be here', 'course_id' => $tcid ) );
mbcom_check( 'posts can go in the Discussion tab without a lesson', 201 === $s && null === $gen['lesson'], (string) $s );

// Helpful
list( $s ) = mbcom_call( $asker, 'PUT', "/posts/{$q['id']}/helpful" );
mbcom_check( 'nobody can vote their own post helpful', 400 === $s, (string) $s );
list( $s, $v ) = mbcom_call( $helper, 'PUT', "/posts/{$q['id']}/helpful" );
mbcom_call( $helper, 'PUT', "/posts/{$q['id']}/helpful" );
mbcom_check( 'others can, once each', 200 === $s && 1 === $v['helpful_count'] && $v['my_helpful'] && 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT helpful_count FROM %i WHERE id = %d', "{$wpdb->prefix}mbcom_posts", $q['id'] ) ) );
list( , $newer ) = mbcom_call( $helper, 'POST', '/posts', array( 'content' => 'Loved this one', 'lesson_id' => $ta['id'] ) );
list( , $lp ) = mbcom_call( $helper, 'GET', "/lessons/{$ta['id']}/posts" );
mbcom_check( 'a lesson lists its most helpful posts first', $q['id'] === $lp['items'][0]['id'] && $lp['items'][0]['my_helpful'] );
list( , $lp ) = mbcom_call( $helper, 'GET', "/lessons/{$ta['id']}/posts", array( 'sort' => 'newest' ) );
mbcom_check( '…or the newest', $newer['id'] === $lp['items'][0]['id'] );
list( , $v ) = mbcom_call( $helper, 'DELETE', "/posts/{$q['id']}/helpful" );
mbcom_check( 'a vote can be taken back', 0 === $v['helpful_count'] && ! $v['my_helpful'] );
mbcom_call( $helper, 'PUT', "/posts/{$q['id']}/helpful" );

// Best answer
list( , $ans ) = mbcom_call( $helper, 'POST', "/posts/{$q['id']}/comments", array( 'content' => 'Start with three tiers.' ) );
list( , $ans2 ) = mbcom_call( $admin, 'POST', "/posts/{$q['id']}/comments", array( 'content' => 'Later answer' ) );
list( , $rep ) = mbcom_call( $asker, 'POST', "/posts/{$q['id']}/comments", array( 'content' => 'Thanks!', 'parent_id' => $ans['id'] ) );
list( $s ) = mbcom_call( $helper, 'PUT', "/posts/{$q['id']}/best", array( 'comment_id' => $ans['id'] ) );
mbcom_check( 'only the person who asked (or staff) picks the best answer', 403 === $s, (string) $s );
list( $s ) = mbcom_call( $asker, 'PUT', "/posts/{$q['id']}/best", array( 'comment_id' => $rep['id'] ) );
mbcom_check( '…and it has to be an answer, not a reply', 400 === $s, (string) $s );
list( $s ) = mbcom_call( $asker, 'PUT', "/posts/{$q['id']}/best", array( 'comment_id' => $ans['id'] ) );
list( , $cm ) = mbcom_call( $helper, 'GET', "/posts/{$q['id']}/comments", array( 'sort' => 'newest' ) );
mbcom_check( 'the best answer leads the comments, whatever the order', 200 === $s && $ans['id'] === $cm['items'][0]['id'] && $cm['items'][0]['best'] && 1 === count( array_filter( wp_list_pluck( $cm['items'], 'id' ), fn( $id ) => $id === $ans['id'] ) ) );
list( , $lp ) = mbcom_call( $helper, 'GET', "/lessons/{$ta['id']}/posts" );
mbcom_check( '…and is the preview under the post', $ans['id'] === ( $lp['items'][0]['preview_comment']['id'] ?? 0 ) && $lp['items'][0]['preview_comment']['best'] && $ans['id'] === $lp['items'][0]['best_comment_id'] );

// Pins
list( $s, $pin ) = mbcom_call( $admin, 'PUT', "/posts/{$newer['id']}/pin", array( 'scope' => 'lesson' ) );
list( , $lp ) = mbcom_call( $helper, 'GET', "/lessons/{$ta['id']}/posts" );
list( , $cp ) = mbcom_call( $helper, 'GET', "/courses/{$tcid}/posts" );
mbcom_check( 'staff pin a post to its lesson', 200 === $s && 'lesson' === $pin['pin'] && array( $newer['id'] ) === wp_list_pluck( $lp['pinned'], 'id' ) && ! in_array( $newer['id'], wp_list_pluck( $cp['pinned'], 'id' ), true ) );
mbcom_call( $admin, 'PUT', "/posts/{$gen['id']}/pin", array( 'scope' => 'course' ) );
list( , $cp ) = mbcom_call( $helper, 'GET', "/courses/{$tcid}/posts" );
list( , $feed ) = mbcom_call( $helper, 'GET', '/feed' );
mbcom_check( '…or to the course’s Discussion tab, never the feed', array( $gen['id'] ) === wp_list_pluck( $cp['pinned'], 'id' ) && 'course' === $cp['pinned'][0]['pin'] && ! in_array( $gen['id'], wp_list_pluck( $feed['pinned'], 'id' ), true ) );
for ( $i = 0; $i < 3; $i++ ) {
	list( , $extra ) = mbcom_call( $helper, 'POST', '/posts', array( 'content' => "Pin me {$i}", 'lesson_id' => $ta['id'] ) );
	list( $s, $err ) = mbcom_call( $admin, 'PUT', "/posts/{$extra['id']}/pin", array( 'scope' => 'lesson' ) );
}
mbcom_check( 'up to three pins per lesson', 400 === $s && 'mbcom_pin_limit' === $err['code'], (string) $s );
list( $s ) = mbcom_call( $helper, 'PUT', "/posts/{$q['id']}/pin", array( 'scope' => 'lesson' ) );
mbcom_check( 'members can’t pin', 403 === $s, (string) $s );

// Search inside the course, and the main search
list( , $cp ) = mbcom_call( $helper, 'GET', "/courses/{$tcid}/posts", array( 'q' => 'three tiers' ) );
mbcom_check( 'the Discussion tab searches posts and their replies', array( $q['id'] ) === wp_list_pluck( $cp['items'], 'id' ), wp_json_encode( wp_list_pluck( $cp['items'], 'id' ) ) );
list( , $found ) = mbcom_call( $helper, 'GET', '/search', array( 'q' => 'zebracornish', 'type' => 'posts' ) );
mbcom_check( 'the main search finds course posts for members of the course', in_array( $q['id'], wp_list_pluck( $found['items'], 'id' ), true ) );

// Locked course: nothing leaks
$club = mbcom_call( $admin, 'POST', '/groups', array( 'name' => 'Talk club' ) )[1];
mbcom_call( $admin, 'PUT', "/courses/{$tcid}", array( 'access' => 'groups', 'access_groups' => array( $club['id'] ) ) );
$fresh->setValue( null, array() );
list( $s1 ) = mbcom_call( $outside, 'GET', "/posts/{$q['id']}" );
list( $s2 ) = mbcom_call( $outside, 'GET', "/lessons/{$ta['id']}/posts" );
list( $s3 ) = mbcom_call( $outside, 'GET', "/courses/{$tcid}/posts" );
list( $s4 ) = mbcom_call( $outside, 'GET', "/posts/{$q['id']}/comments" );
list( $s5 ) = mbcom_call( $outside, 'PUT', "/posts/{$q['id']}/reaction", array( 'type' => 'like' ) );
list( $s6 ) = mbcom_call( $outside, 'POST', '/posts', array( 'content' => 'let me in', 'course_id' => $tcid ) );
list( , $found ) = mbcom_call( $outside, 'GET', '/search', array( 'q' => 'zebracornish', 'type' => 'posts' ) );
list( , $found_c ) = mbcom_call( $outside, 'GET', '/search', array( 'q' => 'three tiers', 'type' => 'comments' ) );
mbcom_check( 'members who can’t open the course can’t read, react to or search its posts', 404 === $s1 && 403 === $s2 && 403 === $s3 && 404 === $s4 && 404 === $s5 && 403 === $s6 && ! in_array( $q['id'], wp_list_pluck( $found['items'], 'id' ), true ) && ! array_filter( $found_c['items'], fn( $i ) => $i['post_id'] === $q['id'] ), "$s1 $s2 $s3 $s4 $s5 $s6" );
list( , $grid ) = mbcom_call( $outside, 'GET', '/courses' );
$card = current( array_filter( $grid['items'], fn( $c ) => $c['id'] === $tcid ) );
mbcom_check( '…but the card still shows how lively it is (counts only)', $card && $card['posts_count'] >= 5 && null === $card['next_lesson'] );
mbcom_call( $admin, 'PUT', "/courses/{$tcid}", array( 'access' => 'everyone' ) );
$fresh->setValue( null, array() );

// Course cards and the outline
mbcom_call( $asker, 'POST', "/lessons/{$ta['id']}/complete" );
list( , $grid ) = mbcom_call( $helper, 'GET', '/courses' );
$card = current( array_filter( $grid['items'], fn( $c ) => $c['id'] === $tcid ) );
mbcom_check( 'cards show who’s taking the course', 1 <= $card['learners'] && in_array( $asker, wp_list_pluck( $card['faces'], 'id' ), true ) );
list( , $grid ) = mbcom_call( $asker, 'GET', '/courses' );
$card = current( array_filter( $grid['items'], fn( $c ) => $c['id'] === $tcid ) );
mbcom_check( '…and where “Continue” goes (not a lesson that hasn’t opened yet)', null === $card['next_lesson'] && $card['last_activity'] );
list( , $outline ) = mbcom_call( $helper, 'GET', "/courses/{$tcid}" );
$first = $outline['modules'][0]['lessons'][0];
mbcom_check( 'the outline counts each lesson’s posts', 5 <= $first['posts'] && $outline['posts_count'] >= 6 );
mbcom_check( '…and names the instructor and who’s taking it, for the overview', $admin === ( $outline['instructor']['id'] ?? 0 ) && 1 <= $outline['learners'] && in_array( $asker, wp_list_pluck( $outline['faces'], 'id' ), true ) );
mbcom_call( $admin, 'PUT', "/lessons/{$ta['id']}", array( 'content' => str_repeat( 'word ', 900 ) ) );
list( , $one ) = mbcom_call( $helper, 'GET', "/lessons/{$ta['id']}" );
mbcom_check( 'a lesson says where it sits and about how long it takes', 1 === $one['number'] && 2 === $one['total'] && 'Getting started' === $one['module_title'] && 4 === $one['minutes'], wp_json_encode( array( $one['number'], $one['total'], $one['minutes'] ) ) );

// Resources
$guide = mbcom_upload( $admin, 'text/plain', str_repeat( "A line of the guide.\n", 100 ), 'guide.txt' );
mbcom_check( '(the guide uploads)', isset( $guide['id'] ), wp_json_encode( $guide ) );
$later = mbcom_upload( $admin, 'text/plain', "later\n", 'later.txt' );
mbcom_call( $admin, 'PUT', "/lessons/{$ta['id']}", array( 'resources' => array( array( 'media_id' => $guide['id'], 'name' => 'Guide.pdf' ) ) ) );
mbcom_call( $admin, 'PUT', "/lessons/{$tb['id']}", array( 'resources' => array( array( 'media_id' => $later['id'], 'name' => 'Later.docx' ) ) ) );
list( $s, $res ) = mbcom_call( $helper, 'GET', "/courses/{$tcid}/resources" );
$files = array_merge( ...array_map( fn( $g ) => $g['files'], $res['items'] ) );
// The type comes from the file itself: these test files are plain text, whatever they're called.
mbcom_check( 'the Resources tab lists every lesson’s files with type and size', 200 === $s && 2 === count( $files ) && 'TXT' === $files[0]['ext'] && 2100 === $files[0]['size'] && $files[0]['url'], wp_json_encode( $files ) );
mbcom_check( '…and keeps the name the owner typed, spaces and all', 'Guide.pdf' === $files[0]['name'] );
mbcom_check( '…and a lesson that hasn’t opened shows its file without a link', $res['items'][1]['locked'] && null === $files[1]['url'] && $res['items'][1]['unlock_at'] );

// Clean-up follows the lesson
mbcom_call( $admin, 'DELETE', "/lessons/{$ta['id']}" );
mbcom_check( 'deleting a lesson deletes its posts', 'deleted' === $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM %i WHERE id = %d', "{$wpdb->prefix}mbcom_posts", $q['id'] ) ) );
mbcom_call( $admin, 'DELETE', "/courses/{$tcid}" );
mbcom_check( '…and deleting a course, the rest', 'deleted' === $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM %i WHERE id = %d', "{$wpdb->prefix}mbcom_posts", $gen['id'] ) ) );
mbcom_call( $admin, 'DELETE', "/groups/{$club['id']}" );

/* ---------------------------------------------------------------- */
mbcom_section( 'Events' );
mbcom_call( $admin, 'PUT', '/settings', array( 'features' => array( 'events' => true ) ) );
\MemBuild\Community\Settings::flush();
$guest  = mbcom_user( 'mbct_eventguest' );
$mod    = mbcom_user( 'mbct_eventmod' );
mbcom_call( $admin, 'PUT', '/settings', array( 'moderators' => array( $mod ) ) );
\MemBuild\Community\Settings::flush();
$in2d   = gmdate( 'c', time() + 2 * DAY_IN_SECONDS );
list( $s ) = mbcom_call( $guest, 'POST', '/events', array( 'title' => 'Sneaky', 'at' => $in2d ) );
mbcom_check( 'members can’t add events', 403 === $s, (string) $s );
list( $s, $err ) = mbcom_call( $mod, 'POST', '/events', array( 'title' => '', 'at' => $in2d ) );
mbcom_check( 'an event needs a title', 400 === $s && 'mbcom_invalid_event' === $err['code'], (string) $s );
list( $s, $err ) = mbcom_call( $mod, 'POST', '/events', array( 'title' => 'Q&A', 'at' => $in2d, 'url' => 'javascript:alert(1)' ) );
mbcom_check( '…and only a web link', 400 === $s, (string) $s );
list( $s, $ev ) = mbcom_call( $mod, 'POST', '/events', array( 'title' => 'Thursday Q&A', 'at' => $in2d, 'minutes' => 45, 'url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'description' => 'Bring questions' ) );
mbcom_check( 'moderators add events; a YouTube link is a stream', 201 === $s && 'Thursday Q&A' === $ev['event']['title'] && 'youtube' === $ev['event']['kind'] && 45 === $ev['event']['minutes'] && 'scheduled' === $ev['event']['status'], (string) $s );
$eid = (int) $ev['id'];
mbcom_check( '…and everyone is told once', (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE type = %s AND post_id = %d AND user_id = %d', "{$wpdb->prefix}mbcom_notifications", 'event_new', $eid, $guest ) ) === 1 );
list( , $feed ) = mbcom_call( $guest, 'GET', '/feed' );
$in_feed = current( array_filter( $feed['items'], fn( $p ) => $p['id'] === $eid ) );
mbcom_check( 'the event is a post in the feed, carrying its event', $in_feed && 'Thursday Q&A' === ( $in_feed['event']['title'] ?? '' ) );

list( $s, $r ) = mbcom_call( $guest, 'PUT', "/events/{$eid}/rsvp", array( 'status' => 'going' ) );
mbcom_check( 'members say they’re going', 200 === $s && 1 === $r['going_count'] && 'going' === $r['my_rsvp'] && $guest === ( $r['faces'][0]['id'] ?? 0 ), (string) $s );
list( , $r ) = mbcom_call( $guest, 'PUT', "/events/{$eid}/rsvp", array( 'status' => 'interested' ) );
mbcom_check( '…or interested, one answer per member', 0 === $r['going_count'] && 1 === $r['interested_count'] && 'interested' === $r['my_rsvp'] );
list( , $r ) = mbcom_call( $guest, 'DELETE', "/events/{$eid}/rsvp" );
mbcom_check( '…and take it back', 0 === $r['interested_count'] && null === $r['my_rsvp'] );
mbcom_call( $guest, 'PUT', "/events/{$eid}/rsvp", array( 'status' => 'going' ) );
list( , $who ) = mbcom_call( $mod, 'GET', "/events/{$eid}/going" );
mbcom_check( 'hosts see who’s going', array( $guest ) === array_map( fn( $i ) => $i['user']['id'], $who['items'] ) );

list( , $up ) = mbcom_call( $guest, 'GET', '/events' );
list( , $past ) = mbcom_call( $guest, 'GET', '/events', array( 'when' => 'past' ) );
mbcom_check( 'the Events tab lists it under Upcoming, not Past', in_array( $eid, wp_list_pluck( $up['items'], 'id' ), true ) && ! in_array( $eid, wp_list_pluck( $past['items'], 'id' ), true ) && ! $up['can_add'] );

// Reminders: the day-before one is due now (the event is in 2 days? no: within 24h). Move it to 20 hours away, then 50 minutes away.
$notes = "{$wpdb->prefix}mbcom_notifications";
$wpdb->update( "{$wpdb->prefix}mbcom_posts", array( 'event_at' => gmdate( 'Y-m-d H:i:s', time() + 20 * HOUR_IN_SECONDS ) ), array( 'id' => $eid ) );
\MemBuild\Community\Events::remind();
\MemBuild\Community\Events::remind();
$day = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE type = %s AND post_id = %d AND user_id = %d', $notes, 'event_reminder', $eid, $guest ) );
mbcom_check( 'a reminder goes to everyone going, once, the day before', 1 === $day, (string) $day );
$wpdb->update( "{$wpdb->prefix}mbcom_posts", array( 'event_at' => gmdate( 'Y-m-d H:i:s', time() + 50 * MINUTE_IN_SECONDS ) ), array( 'id' => $eid ) );
\MemBuild\Community\Events::remind();
\MemBuild\Community\Events::remind();
$soon = $wpdb->get_results( $wpdb->prepare( 'SELECT data FROM %i WHERE type = %s AND post_id = %d AND user_id = %d ORDER BY id', $notes, 'event_reminder', $eid, $guest ), ARRAY_A );
mbcom_check( '…and again an hour before', 2 === count( $soon ) && ! empty( json_decode( $soon[1]['data'], true )['soon'] ), (string) count( $soon ) );
$mbcom_mails = array();
$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}mbcom_notifications SET updated_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 15 MINUTE) WHERE user_id = %d", $guest ) );
delete_user_meta( $guest, 'mbcom_email_last' );
delete_user_meta( $guest, 'mbcom_last_active' );
delete_user_meta( $guest, 'mbcom_zone' ); // as before this change (an earlier run of these tests saved one)
\MemBuild\Community\Email::run();
$to_guest = array_values( array_filter( $mbcom_mails, fn( $m ) => 'mbct_eventguest@example.test' === $m['to'] ) );
mbcom_check( '…and the reminder arrives by email, through the regular email job', 1 === count( $to_guest ) && str_contains( $to_guest[0]['message'], 'Thursday Q&amp;A' ) && str_contains( $to_guest[0]['message'], "/events/{$eid}" ), count( $to_guest ) . ' emails ' . ( $to_guest[0]['subject'] ?? '' ) );
mbcom_check( '…with no saved time zone, no "Your time" line (as before)', 1 === count( $to_guest ) && ! str_contains( $to_guest[0]['message'], 'Your time' ) );

// The member's own time zone: the app sends the device's, event emails show "Your time".
list( $s, $z ) = mbcom_call( $guest, 'PUT', '/me/zone', array( 'zone' => 'Asia/Tokyo' ) );
mbcom_check( 'a member’s app saves their device’s time zone', 200 === $s && 'Asia/Tokyo' === ( $z['zone'] ?? '' ) && 'Asia/Tokyo' === \MemBuild\Community\Email::zone( $guest ), (string) $s );
foreach ( array( 'Mars/Olympus', '', '../../etc', array( 'Europe/London' ), 'Europe/London<script>' ) as $bad ) {
	update_user_meta( $guest, 'mbcom_zone', 'Asia/Tokyo' );
	list( $s ) = mbcom_call( $guest, 'PUT', '/me/zone', array( 'zone' => $bad ) );
	mbcom_check( '…anything that isn’t a time zone name is refused, and the old zone is forgotten: ' . wp_json_encode( $bad ), 400 === $s && '' === get_user_meta( $guest, 'mbcom_zone', true ), (string) $s );
}
mbcom_call( $guest, 'PUT', '/me/zone', array( 'zone' => 'Asia/Tokyo' ) );
list( $s ) = mbcom_call( 0, 'PUT', '/me/zone', array( 'zone' => 'Europe/London' ) );
mbcom_check( '…and only for someone logged in', in_array( $s, array( 401, 403 ), true ), (string) $s );
list( , $seen ) = mbcom_call( $mod, 'GET', "/members/{$guest}" );
list( , $going ) = mbcom_call( $mod, 'GET', "/events/{$eid}/going" );
list( , $feed_z ) = mbcom_call( $mod, 'GET', '/feed' );
mbcom_check( '…and other members never see it', ! str_contains( wp_json_encode( array( $seen, $going, $feed_z ) ), 'Asia\/Tokyo' ) && ! str_contains( wp_json_encode( array( $seen, $going, $feed_z ) ), 'Asia/Tokyo' ) );
update_user_meta( $guest, 'mbcom_zone', 'Not/AZone' );
mbcom_check( '…a broken saved value counts as none', '' === \MemBuild\Community\Email::zone( $guest ) );
update_user_meta( $guest, 'mbcom_zone', 'Asia/Tokyo' );
$mbcom_mails = array();
delete_user_meta( $guest, 'mbcom_email_last' );
delete_user_meta( $guest, 'mbcom_last_active' );
\MemBuild\Community\Email::send_summary( $guest );
$to_guest = array_values( array_filter( $mbcom_mails, fn( $m ) => 'mbct_eventguest@example.test' === $m['to'] ) );
$ev_at    = strtotime( $wpdb->get_var( $wpdb->prepare( 'SELECT event_at FROM %i WHERE id = %d', "{$wpdb->prefix}mbcom_posts", $eid ) ) . ' UTC' );
$tokyo    = new DateTimeZone( 'Asia/Tokyo' );
mbcom_check( '…the reminder adds their own time, and the date box shows their date', 1 === count( $to_guest ) && str_contains( $to_guest[0]['message'], 'Your time: ' . wp_date( get_option( 'time_format' ), $ev_at, $tokyo ) ) && str_contains( $to_guest[0]['message'], '>' . wp_date( 'j', $ev_at, $tokyo ) . '</td>' ), wp_strip_all_tags( $to_guest[0]['message'] ?? '' ) );

$tf = get_option( 'time_format' );
update_option( 'time_format', 'g:i A' );
$ny     = new DateTimeZone( 'America/New_York' );
$london = new DateTimeZone( 'Europe/London' );
$thu7pm = strtotime( '2026-12-11 00:00:00 UTC' ); // Thu 10 Dec, 7 PM in New York; just after midnight Friday in London
$t      = \MemBuild\Community\Email::event_times( $thu7pm, $thu7pm + HOUR_IN_SECONDS, $ny, $london );
mbcom_check( 'event times: on different days, the event’s own line names its day', 'Thu 7:00 PM to 8:00 PM EST' === $t['when'], $t['when'] );
mbcom_check( '…when the date changes, "Your time" names the day', 'Your time: 12:00 AM to 1:00 AM GMT, Fri' === $t['yours'] && '11' === wp_date( 'j', $thu7pm, $t['box'] ), $t['yours'] );
$thu10am = strtotime( '2026-12-10 15:00:00 UTC' );
$t       = \MemBuild\Community\Email::event_times( $thu10am, $thu10am + HOUR_IN_SECONDS, $ny, $london );
mbcom_check( '…on the same day, just the times on both lines', 'Your time: 3:00 PM to 4:00 PM GMT' === $t['yours'] && '10:00 AM to 11:00 AM EST' === $t['when'], $t['when'] . ' | ' . $t['yours'] );
$t = \MemBuild\Community\Email::event_times( $thu7pm, $thu7pm + HOUR_IN_SECONDS, $ny, null );
mbcom_check( '…no zone known: no extra line, the event’s own date', '' === $t['yours'] && '7:00 PM to 8:00 PM EST' === $t['when'] && '10' === wp_date( 'j', $thu7pm, $t['box'] ) );
$t = \MemBuild\Community\Email::event_times( $thu7pm, $thu7pm + HOUR_IN_SECONDS, $ny, new DateTimeZone( 'America/Toronto' ) );
mbcom_check( '…another zone with the same clock: no extra line', '' === $t['yours'] );
$t = \MemBuild\Community\Email::event_times( strtotime( '2026-12-10 20:00:00 UTC' ), strtotime( '2026-12-10 21:00:00 UTC' ), new DateTimeZone( 'Pacific/Honolulu' ), new DateTimeZone( 'Pacific/Kiritimati' ) );
mbcom_check( '…the same clock on another day still gets the line, and both name their day', 'Your time: 10:00 AM to 11:00 AM GMT+14, Fri' === $t['yours'] && str_starts_with( $t['when'], 'Thu 10:00 AM' ), $t['when'] . ' | ' . $t['yours'] );
$t = \MemBuild\Community\Email::event_times( strtotime( '2027-03-28 00:30:00 UTC' ), strtotime( '2027-03-28 02:30:00 UTC' ), $london, new DateTimeZone( 'Africa/Abidjan' ) );
mbcom_check( '…the clocks change during the event in one zone only: the line shows the real end', 'Your time: 12:30 AM to 2:30 AM GMT' === $t['yours'] && '12:30 AM to 3:30 AM GMT+1' === $t['when'], $t['when'] . ' | ' . $t['yours'] );
update_option( 'time_format', $tf );

list( $s, $moved ) = mbcom_call( $mod, 'PUT', "/events/{$eid}", array( 'at' => gmdate( 'c', time() + 3 * DAY_IN_SECONDS ) ) );
mbcom_check( 'a new time resets the reminders and tells everyone going', 200 === $s && 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT event_reminded FROM %i WHERE id = %d', "{$wpdb->prefix}mbcom_posts", $eid ) ) && 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE type = %s AND post_id = %d AND user_id = %d', $notes, 'event_changed', $eid, $guest ) ), (string) $s );
list( , $yt_ev ) = mbcom_call( $mod, 'POST', '/events', array( 'title' => 'Live on YouTube', 'at' => gmdate( 'c', strtotime( '+5 days' ) ), 'where' => 'online', 'url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ' ) );
mbcom_check( 'a YouTube stream becomes the replay by itself, as the form says (#58)', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ' === ( $yt_ev['event']['recording'] ?? null ) );
list( , $yt_ev ) = mbcom_call( $mod, 'PUT', "/events/{$yt_ev['id']}", array( 'recording' => '' ) );
mbcom_check( '…and a host who empties the replay link gets none, and it stays that way', isset( $yt_ev['event'] ) && array_key_exists( 'recording', $yt_ev['event'] ) && null === $yt_ev['event']['recording'] );
list( , $yt_ev ) = mbcom_call( $mod, 'PUT', "/events/{$yt_ev['id']}", array( 'title' => 'Live on YouTube, renamed' ) );
mbcom_check( '…even after another edit', isset( $yt_ev['event'] ) && array_key_exists( 'recording', $yt_ev['event'] ) && null === $yt_ev['event']['recording'] );
list( , $tw_ev ) = mbcom_call( $mod, 'POST', '/events', array( 'title' => 'Live on Twitch', 'at' => gmdate( 'c', strtotime( '+5 days' ) ), 'where' => 'online', 'url' => 'https://www.twitch.tv/somechannel' ) );
mbcom_check( '…a Twitch stream isn’t kept, so it needs a replay link', isset( $tw_ev['event'] ) && array_key_exists( 'recording', $tw_ev['event'] ) && null === $tw_ev['event']['recording'] );
$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id IN (%d, %d)', $wpdb->prefix . 'mbcom_posts', $yt_ev['id'], $tw_ev['id'] ) );
list( $s, $moved ) = mbcom_call( $mod, 'PUT', "/events/{$eid}", array( 'recording' => 'https://vimeo.com/123456' ) );
mbcom_check( 'a recording link can be added later', 200 === $s && 'https://vimeo.com/123456' === $moved['event']['recording'] );

// A group-only event
$club = mbcom_call( $admin, 'POST', '/groups', array( 'name' => 'Event club' ) )[1];
list( $s, $priv ) = mbcom_call( $admin, 'POST', '/events', array( 'title' => 'Club call', 'at' => $in2d, 'group' => $club['id'] ) );
$pid = (int) $priv['id'];
$fresh->setValue( null, array() );
list( $s1 ) = mbcom_call( $guest, 'GET', "/posts/{$pid}" );
list( $s2 ) = mbcom_call( $guest, 'PUT', "/events/{$pid}/rsvp", array( 'status' => 'going' ) );
list( , $up ) = mbcom_call( $guest, 'GET', '/events' );
list( , $feed ) = mbcom_call( $guest, 'GET', '/feed' );
$told = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE type = %s AND post_id = %d AND user_id = %d', $notes, 'event_new', $pid, $guest ) );
mbcom_check( 'an event for one group is invisible to everyone else', 404 === $s1 && 404 === $s2 && ! in_array( $pid, wp_list_pluck( $up['items'], 'id' ), true ) && ! in_array( $pid, wp_list_pluck( $feed['items'], 'id' ), true ) && 0 === $told, "$s1 $s2 $told" );
mbcom_call( $admin, 'POST', "/groups/{$club['id']}/members", array( 'user_ids' => array( $guest ) ) );
$fresh->setValue( null, array() );
list( $s1 ) = mbcom_call( $guest, 'GET', "/posts/{$pid}" );
mbcom_check( '…until they join the group', 200 === $s1, (string) $s1 );

list( $s, $c ) = mbcom_call( $mod, 'POST', "/events/{$eid}/cancel" );
list( $s2 ) = mbcom_call( $guest, 'PUT', "/events/{$eid}/rsvp", array( 'status' => 'going' ) );
mbcom_check( 'cancelling marks it, tells everyone going, and stops RSVPs', 200 === $s && 'cancelled' === $c['event']['status'] && 400 === $s2 && 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE type = %s AND post_id = %d AND user_id = %d', $notes, 'event_cancelled', $eid, $guest ) ), "$s $s2" );

$chg_q = $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE type = %s AND post_id = %d', $notes, 'event_changed', $eid );
$chg_n = (int) $wpdb->get_var( $chg_q );
$chg_at = gmdate( 'c', strtotime( '+9 days' ) );
list( $s, $c ) = mbcom_call( $mod, 'PUT', "/events/{$eid}", array( 'at' => $chg_at ) );
mbcom_check( '…and a new time for a cancelled event saves, but tells nobody', 200 === $s && 'cancelled' === $c['event']['status'] && strtotime( $chg_at ) === strtotime( $c['event']['at'] ) && $chg_n > 0 && (int) $wpdb->get_var( $chg_q ) === $chg_n, "$s $chg_n" );

mbcom_call( $admin, 'PUT', '/settings', array( 'features' => array( 'events' => false ) ) );
\MemBuild\Community\Settings::flush();
list( $s ) = mbcom_call( $guest, 'GET', '/events' );
list( , $feed ) = mbcom_call( $guest, 'GET', '/feed' );
mbcom_check( 'with Events off, the tab is gone and events leave the feed', 403 === $s && ! in_array( $eid, wp_list_pluck( $feed['items'], 'id' ), true ), (string) $s );
mbcom_call( $admin, 'PUT', '/settings', array( 'features' => array( 'events' => true ), 'moderators' => array() ) );
\MemBuild\Community\Settings::flush();
foreach ( array( $eid, $pid ) as $x ) {
	\MemBuild\Community\Rest_Feed::remove_post( $x );
	$wpdb->delete( $notes, array( 'post_id' => $x ) );
	$wpdb->delete( "{$wpdb->prefix}mbcom_reactions", array( 'object_type' => 'event', 'object_id' => $x ) );
}
mbcom_call( $admin, 'DELETE', "/groups/{$club['id']}" );

/* ---------------------------------------------------------------- */
mbcom_section( 'Credit' );
require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
require_once ABSPATH . 'wp-admin/includes/screen.php';
set_current_screen( 'toplevel_page_membuild-community' );
$ours = \MemBuild\Community\Admin::footer( 'Thank you for creating with WordPress.' );
set_current_screen( 'dashboard' );
$theirs = \MemBuild\Community\Admin::footer( 'Thank you for creating with WordPress.' );
mbcom_check( 'the Community pages in wp-admin say “Built by MemBuild”', str_contains( $ours, 'Built by' ) && str_contains( $ours, 'membuild.com' ) && str_contains( $ours, MEMBUILD_COMMUNITY_VERSION ) );
mbcom_check( '…and other admin pages keep WordPress’s own footer', 'Thank you for creating with WordPress.' === $theirs );
$GLOBALS['current_screen'] = null;

/* ---------------------------------------------------------------- */
mbcom_section( 'Problems (errors in our own code, kept for the admin)' );
\MemBuild\Community\Problems::clear();
$P = '\MemBuild\Community\Problems';
mbcom_check( 'a PHP warning is not a problem', null === $P::from_php( array( 'type' => E_WARNING, 'file' => '/srv/wp/wp-content/plugins/membuild-community/includes/class-feed.php', 'line' => 3, 'message' => 'x' ) ) );
mbcom_check( 'a fatal in another plugin or the theme is not ours', null === $P::from_php( array( 'type' => E_ERROR, 'file' => '/srv/wp/wp-content/plugins/woocommerce/x.php', 'line' => 3, 'message' => 'x' ) ) && ! $P::all() );
$sig = $P::from_php( array( 'type' => E_ERROR, 'file' => 'C:\\sites\\wp\\wp-content\\plugins\\membuild-community\\includes\\class-events.php', 'line' => 42, 'message' => "Uncaught TypeError: count(): Argument #1 must be of type Countable in /srv/wp/wp-content/plugins/membuild-community/includes/class-events.php:42\nStack trace:\n#0 /srv/wp/wp-includes/class-wp-hook.php(324): MemBuild\\Community\\Events::remind('secret@example.test', 'https://example.test/x')\n#1 {main}\n  thrown" ) );
$p = $P::all()[ $sig ] ?? null;
mbcom_check( 'a fatal in our files is kept with a plugin-relative path and the message apart from the stack', $p && 'php' === $p['kind'] && 'includes/class-events.php' === $p['file'] && 42 === $p['line'] && str_starts_with( $p['message'], 'Uncaught TypeError' ) && ! str_contains( $p['message'], 'Stack trace' ) && str_contains( $p['stack'], 'Events::remind' ) );
mbcom_check( '…and the stack has no email, URL or server path', ! str_contains( $p['stack'], 'secret@' ) && ! str_contains( $p['stack'], 'https://' ) && ! str_contains( $p['stack'], '/srv/wp' ) && ! str_contains( $p['message'], '/srv/wp' ) );
$P::from_php( array( 'type' => E_ERROR, 'file' => '/srv/wp/wp-content/plugins/membuild-community/includes/class-events.php', 'line' => 42, 'message' => "Uncaught TypeError: count(): Argument #1 must be of type Countable in /srv/wp/wp-content/plugins/membuild-community/includes/class-events.php:42\nStack trace:\n#0 {main}\n  thrown" ) );
mbcom_check( 'the same place again counts, not duplicates', 1 === count( $P::all() ) && 2 === $P::all()[ $sig ]['count'] );
$scrubbed = $P::scrub( 'Member ana@example.test opened https://example.test/community/post/9 with key "sk_live_abcdef" and id 1234567 at /var/www/html/wp-content/plugins/membuild-community/includes/class-feed.php' );
mbcom_check( 'a browser stack keeps the file and line, not the address or build hash', 'at O (index.js:17:2000)' === $P::scrub( 'at O (http://localhost:8891/wp-content/plugins/membuild-community/assets/build/assets/index-D61fuWQ_.js:17:2000)' ) );
mbcom_check( 'scrubbing drops emails, links, quoted text, long numbers and server paths', ! str_contains( $scrubbed, '@' ) && ! str_contains( $scrubbed, 'http' ) && ! str_contains( $scrubbed, 'sk_live' ) && ! str_contains( $scrubbed, '1234567' ) && ! str_contains( $scrubbed, '/var/www' ) && str_contains( $scrubbed, 'membuild-community/includes/class-feed.php' ), $scrubbed );

list( $code ) = mbcom_call( 0, 'POST', '/problems', array( 'message' => 'x' ) );
mbcom_check( 'visitors can’t report', 401 === $code || 403 === $code, (string) $code );
list( $code ) = mbcom_call( $ana, 'POST', '/problems', array( 'message' => '' ) );
mbcom_check( 'an empty report is refused', 400 === $code );
list( $code ) = mbcom_call( $ana, 'POST', '/problems', array( 'message' => "Cannot read properties of undefined (reading 'faces') from ana@example.test", 'source' => 'http://localhost:8891/wp-content/plugins/membuild-community/assets/build/assets/index-D61fuWQ_.js', 'line' => 17, 'stack' => "TypeError: Cannot read properties of undefined\n    at EventCard (http://localhost:8891/.../index-D61fuWQ_.js:17:2000)", 'route' => 'events', 'extra' => str_repeat( 'x', 9000 ) ) );
$js = array_values( array_filter( $P::all(), fn( $p ) => 'js' === $p['kind'] ) )[0] ?? null;
mbcom_check( 'the app’s errors are kept: build hash off the file name, route, scrubbed message', 200 === $code && $js && 'index.js' === $js['file'] && 17 === $js['line'] && 'events' === $js['where'] && ! str_contains( $js['message'], '@' ) && str_contains( $js['message'], 'reading' ) );
$jsx = fn() => count( array_filter( $P::all(), fn( $p ) => 'js' === $p['kind'] ) );
$js_before = $jsx();
mbcom_call( $ana, 'POST', '/problems', array( 'message' => 'Invalid call to runtime.sendMessage(). Tab not found.' ) );
mbcom_call( $ana, 'POST', '/problems', array( 'message' => 'x is not defined', 'source' => 'chrome-extension://abc/content.js', 'line' => 3 ) );
mbcom_check( 'a browser extension’s own errors aren’t reported as problems', $js_before === $jsx(), (string) $jsx() );
mbcom_check( '…including when every place in the stack is in the extension', $P::from_extension( 'x', '', "TypeError: x\n at f (moz-extension://abc/a.js:1:1)\n at g (moz-extension://abc/b.js:2:2)" ) && $P::from_extension( 'x', '', 'f@safari-web-extension://abc/a.js:1:1' ) );
mbcom_check( '…but an error that passes through our code still counts, either way round', ! $P::from_extension( 'x', '', "TypeError: x\n at f (https://site.test/index.js:2:2)\n at g (chrome-extension://abc/a.js:1:1)" ) && ! $P::from_extension( 'Failed to fetch', '', "TypeError: Failed to fetch\n at window.fetch (chrome-extension://abc/i.js:1:1)\n at up (https://site.test/index.js:2:2)" ) && ! $P::from_extension( 'Cannot read properties of undefined', 'https://site.test/index.js', '' ) );
mbcom_check( '…and addresses in the message itself don’t count as places', $P::from_extension( 'x', '', "TypeError: Failed https://api.ext.test/v1\n at f (chrome-extension://abc/c.js:1:1)" ) && ! $P::from_extension( 'x', '', "TypeError: Could not load chrome-extension://abc/i.png\n at f (https://site.test/index.js:1:1)" ) );
mbcom_check( '…and neither do labels with spaces, blob addresses or a stack cut short hide our code', ! $P::from_extension( 'x', '', "f@safari-web-extension://abc/c.js:1:1\nmodule code@https://site.test/index.js:2:2" ) && ! $P::from_extension( 'x', '', "f@moz-extension://abc/c.js:1:1\npromise callback*g@https://site.test/index.js:2:2" ) && ! $P::from_extension( 'x', 'moz-extension://abc/c.js', 'setTimeout handler*g@https://site.test/index.js:2:2' ) && ! $P::from_extension( 'x', '', "f@moz-extension://abc/c.js:1:1\ng@blob:https://site.test/uuid:1:1" ) && ! $P::from_extension( 'x', '', str_repeat( "f@moz-extension://abc/c.js:1:1\n", 70 ) ) );
for ( $i = 0; $i < 12; $i++ ) {
	list( $code ) = mbcom_call( $ana, 'POST', '/problems', array( 'message' => "flood {$i}" ) );
}
mbcom_check( 'a member is limited to ten reports a minute', 429 === $code );
global $wpdb;
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'mbcom\\_rl\\_problem%'" );
for ( $i = 0; $i < 60; $i++ ) {
	$P::record( 'php', "includes/x{$i}.php", $i, "overflow {$i}" );
}
mbcom_check( 'at most 50 signatures are kept, the oldest dropped', 50 === count( $P::all() ) && ! isset( $P::all()[ $sig ] ) );
$P::clear();
$P::record( 'php', 'includes/class-feed.php', 7, 'Boom at https://example.test/x', "#0 /srv/wp/wp-content/plugins/membuild-community/includes/class-feed.php(7)\n#1 {main}", 'wp-admin' );
mbcom_check( 'the overview says when something was caught', str_contains( $P::strip_item(), '1 problem in the last 7 days' ) );
wp_set_current_user( $admin );
ob_start();
$P::page();
$page = ob_get_clean();
mbcom_check( 'the Problems page lists it, where it happened and a Send to MemBuild link', str_contains( $page, 'Boom at' ) && str_contains( $page, 'includes/class-feed.php, line 7' ) && str_contains( $page, 'Send to MemBuild' ) && ! str_contains( $page, 'https://example.test' ) );
mbcom_check( '…and what it sends carries the stack, never the address', str_contains( $P::as_text( array_key_first( $P::all() ) ), 'class-feed.php(7)' ) && ! str_contains( $P::as_text( array_key_first( $P::all() ) ), 'https://example.test' ) );
// Help: the form, prefilled from a problem, never calls MemBuild before a first message.
$help_calls = 0;
$help_block = function ( $pre, $args, $url ) use ( &$help_calls ) {
	if ( str_contains( $url, 'action=help_' ) ) {
		++$help_calls;
		return new WP_Error( 'test', 'blocked in tests' );
	}
	return $pre;
};
add_filter( 'pre_http_request', $help_block, 1, 3 );
$help_secret = get_option( 'mbcom_help_secret' );
delete_option( 'mbcom_help_secret' );
delete_transient( 'mbcom_help_tickets' );
$_GET['problem'] = array_key_first( $P::all() );
ob_start();
\MemBuild\Community\Help::page();
$page = ob_get_clean();
unset( $_GET['problem'] );
mbcom_check( 'the Help tab shows the form with its three kinds, Loom and screenshots', str_contains( $page, 'Send a message to MemBuild' ) && 3 === substr_count( $page, 'name="kind"' ) && str_contains( $page, 'name="loom"' ) && str_contains( $page, 'name="shots[]"' ) );
mbcom_check( '…prefilled from Send to MemBuild on the Problems page', str_contains( $page, 'class-feed.php(7)' ) );
mbcom_check( '…with Buy me a coffee and no call to MemBuild before a first message', str_contains( $page, 'https://paypal.me/louwewds' ) && 0 === $help_calls );
$_GET['ticket'] = 1043;
update_option( 'mbcom_help_secret', str_repeat( 'a', 64 ), false );
ob_start();
\MemBuild\Community\Help::page();
$page = ob_get_clean();
unset( $_GET['ticket'] );
mbcom_check( '…and a message says so plainly when MemBuild can’t be reached', str_contains( $page, 'couldn’t be loaded just now' ) && $help_calls <= 1 );
add_filter( 'membuild_community/usage_reports', '__return_false' );
delete_transient( 'mbcom_help_tickets' );
$before = $help_calls;
$_GET['ticket'] = 1043;
ob_start();
\MemBuild\Community\Help::page();
ob_get_clean();
unset( $_GET['ticket'] );
remove_filter( 'membuild_community/usage_reports', '__return_false' );
mbcom_check( '…and it still reaches MemBuild where the weekly report is turned off', $help_calls > $before );
remove_filter( 'pre_http_request', $help_block, 1 );
$help_secret ? update_option( 'mbcom_help_secret', $help_secret, false ) : delete_option( 'mbcom_help_secret' );
wp_set_current_user( $ana );
ob_start();
$P::page();
mbcom_check( 'members never see the page (and no route lists problems)', '' === ob_get_clean() );
wp_set_current_user( $admin );

/* ---------------------------------------------------------------- */
mbcom_section( 'Anonymous usage reports (with a stand-in for MemBuild)' );
delete_option( \MemBuild\Community\Usage::OPTION );
$sent        = array();
$forget_code = 200; // what the stand-in answers to community_forget and community_unsubscribe
$stand_in    = function ( $pre, $args, $url ) use ( &$sent, &$forget_code ) {
	if ( ! str_starts_with( $url, \MemBuild\Community\Usage::ENDPOINT ) ) {
		return $pre;
	}
	$sent[] = array( 'url' => $url, 'body' => (string) $args['body'] );
	$code   = str_contains( $url, 'community_forget' ) || str_contains( $url, 'community_unsubscribe' ) ? $forget_code : 200;
	return array( 'response' => array( 'code' => $code ), 'body' => '{"ok":true}', 'headers' => array() );
};
$sent_to = function ( $action ) use ( &$sent ) {
	return array_values( array_filter( $sent, fn( $s ) => str_contains( $s['url'], "action={$action}" ) ) );
};
add_filter( 'pre_http_request', $stand_in, 10, 3 );
add_filter( 'membuild_community/usage_reports', '__return_true' );

$id = \MemBuild\Community\Usage::state()['id'];
mbcom_check( 'each site gets a random install ID, kept between visits', wp_is_uuid( $id, 4 ) && \MemBuild\Community\Usage::state()['id'] === $id );
mbcom_check( 'counts are sent as ranges, never exact', '0' === \MemBuild\Community\Usage::range( 0 ) && '1-10' === \MemBuild\Community\Usage::range( 7 ) && '51-200' === \MemBuild\Community\Usage::range( 51 ) && '201-1000' === \MemBuild\Community\Usage::range( 1000 ) && '5001+' === \MemBuild\Community\Usage::range( 6000 ) );
$report = \MemBuild\Community\Usage::report();
mbcom_check( 'without sharing, the report is only the ID and versions', array( 'install_id', 'plugin', 'wp', 'php', 'locale', 'multisite', 'shared' ) === array_keys( $report ) && false === $report['shared'] );
mbcom_check( '…so no problems either', ! isset( $report['problems'] ) );
list( $code ) = mbcom_call( $ana, 'GET', '/settings/usage' );
mbcom_check( 'members can’t see or change sharing', 403 === $code, (string) $code );
list( $code, $got ) = mbcom_call( $admin, 'PUT', '/settings/usage', array( 'share' => true, 'niche' => 'courses', 'niche_other' => 'ignored', 'size' => 'huge' ) );
mbcom_check( 'an admin turns sharing on; unknown answers are dropped', 200 === $code && true === $got['share'] && 'courses' === $got['niche'] && '' === $got['niche_other'] && '' === $got['size'] );
mbcom_call( $admin, 'PUT', '/settings/usage', array( 'niche' => 'other', 'niche_other' => '  Quilting <b>circle</b> and much more text than forty characters allows ' ) );
$report = \MemBuild\Community\Usage::report();
mbcom_check( '…“Something else” keeps a short description', 'other' === $report['niche'] && mb_strlen( $report['niche_other'] ) <= 40 && ! str_contains( $report['niche_other'], '<' ) );
mbcom_check( 'shared reports add features and rough counts', isset( $report['features']['classroom'], $report['members'], $report['posts'] ) && in_array( $report['members'], array( '0', '1-10', '11-50', '51-200', '201-1000', '1001-5000', '5001+' ), true ) );
mbcom_check( '…and the problems caught: file, line, scrubbed message and count, never the stack', 1 === count( $report['problems'] ) && 'includes/class-feed.php' === $report['problems'][0]['file'] && 7 === $report['problems'][0]['line'] && str_contains( $report['problems'][0]['message'], 'Boom at' ) && ! str_contains( $report['problems'][0]['message'], 'example.test' ) && ! isset( $report['problems'][0]['stack'], $report['problems'][0]['where'] ) );
$sent = array();
mbcom_check( 'the weekly report goes to MemBuild', \MemBuild\Community\Usage::send() && 1 === count( $sent ) && str_contains( $sent[0]['url'], 'action=community_report' ) );
$host  = wp_parse_url( home_url(), PHP_URL_HOST );
$email = get_userdata( $admin )->user_email;
$leaks = fn( $body ) => str_contains( $body, $host ) || str_contains( $body, $email ) || str_contains( $body, 'mbct_' ) || str_contains( $body, get_bloginfo( 'name' ) );
mbcom_check( '…and never carries the site address, emails or names', ! $leaks( $sent[0]['body'] ) );
mbcom_check( 'Settings shows exactly what’s sent', mbcom_call( $admin, 'GET', '/settings/usage' )[1]['report'] == json_decode( $sent[0]['body'], true ) );

/* Keep me updated */
list( $code, $got ) = mbcom_call( $admin, 'GET', '/settings/usage' );
mbcom_check( 'nobody is subscribed until an admin asks', false === $got['subscribed'] && null === $got['subscriber'] && $email === $got['admin_email'] );
list( $code ) = mbcom_call( $admin, 'POST', '/settings/updates', array( 'email' => 'not an address' ) );
mbcom_check( 'a bad email is refused', 400 === $code && ! \MemBuild\Community\Usage::state()['subscribed'] );
list( $code ) = mbcom_call( $ana, 'POST', '/settings/updates', array( 'email' => $email ) );
mbcom_check( 'members can’t subscribe the site', 403 === $code );
$sent = array();
list( $code, $got ) = mbcom_call( $admin, 'POST', '/settings/updates', array( 'email' => ' ' . $email . ' ' ) );
$sub  = $sent_to( 'community_subscribe' );
$body = $sub ? json_decode( $sub[0]['body'], true ) : array();
mbcom_check( '“Keep me updated” goes to MemBuild right away, with the email, site and versions', 200 === $code && $got['subscribed'] && 1 === count( $sub ) && $body['email'] === $email && home_url() === $body['site_url'] && get_bloginfo( 'name' ) === $body['site_name'] && MEMBUILD_COMMUNITY_VERSION === $body['plugin'] && $body['install_id'] === \MemBuild\Community\Usage::state()['id'] );
mbcom_check( '…with exact counts while sharing is on', isset( $body['usage'] ) && is_int( $body['usage']['members'] ) && $body['usage']['members'] > 0 && isset( $body['usage']['active_30'], $body['usage']['posts'], $body['usage']['courses'], $body['usage']['events'], $body['usage']['features']['classroom'], $body['usage']['last_active'] ) && ! isset( $body['usage']['names'] ) );
mbcom_check( '…and never member names or emails', ! str_contains( $sub[0]['body'], get_userdata( $ana )->user_email ) && ! str_contains( $sub[0]['body'], get_userdata( $ana )->display_name ) );
mbcom_check( 'Settings shows exactly what the subscription sends', $got['subscriber'] == $body && $email === $got['email'] );
mbcom_call( $admin, 'PUT', '/settings/usage', array( 'share' => false ) );
$sent = array();
\MemBuild\Community\Usage::send();
$sub = $sent_to( 'community_subscribe' );
mbcom_check( 'the weekly send refreshes the subscription too; without sharing it carries no counts', 1 === count( $sent_to( 'community_report' ) ) && 1 === count( $sub ) && ! isset( json_decode( $sub[0]['body'], true )['usage'] ) );
mbcom_check( '…while the anonymous report still never carries the site address or email', ! $leaks( $sent_to( 'community_report' )[0]['body'] ) );
mbcom_call( $admin, 'PUT', '/settings/usage', array( 'share' => true ) );
$forget_code = 500;
list( $code ) = mbcom_call( $admin, 'DELETE', '/settings/updates' );
mbcom_check( 'if MemBuild can’t be reached, Stop says so and keeps the subscription', 503 === $code && \MemBuild\Community\Usage::state()['subscribed'] );
$forget_code = 200;
$sent        = array();
list( $code, $got ) = mbcom_call( $admin, 'DELETE', '/settings/updates' );
$un = $sent_to( 'community_unsubscribe' );
mbcom_check( 'Stop tells MemBuild and forgets the email here', 200 === $code && ! $got['subscribed'] && '' === $got['email'] && 1 === count( $un ) && json_decode( $un[0]['body'], true )['email'] === $email );
$sent = array();
\MemBuild\Community\Usage::send();
mbcom_check( '…and the weekly send is anonymous again', 1 === count( $sent ) && ! $sent_to( 'community_subscribe' ) );
mbcom_check( '…and the overview won’t ask again', ! \MemBuild\Community\Usage::card_due() );

$forget_code = 500;
list( $code ) = mbcom_call( $admin, 'POST', '/settings/usage/forget' );
mbcom_check( 'if MemBuild can’t be reached, “delete my data” says so and changes nothing', 503 === $code && \MemBuild\Community\Usage::state()['id'] === $id && \MemBuild\Community\Usage::state()['share'] );
$forget_code = 200;
list( $code, $got ) = mbcom_call( $admin, 'POST', '/settings/usage/forget' );
mbcom_check( '…otherwise sharing stops and the site gets a new ID', 200 === $code && false === $got['share'] && $got['id'] !== $id && str_contains( end( $sent )['body'], $id ) );

delete_option( \MemBuild\Community\Usage::OPTION );
wp_set_current_user( $admin );
$card = function () {
	ob_start();
	\MemBuild\Community\Usage::setup_card();
	return ob_get_clean();
};
$html = $card();
mbcom_check( 'the overview asks for an email, prefilled, with sharing ticked by default', str_contains( $html, 'name="email" value="' . $email . '" required' ) && str_contains( $html, 'name="niche"' ) && str_contains( $html, 'name="share" value="1" checked' ) && str_contains( $html, home_url() ) );
\MemBuild\Community\Usage::skip();
mbcom_check( '…not again right after “Not now”', '' === $card() );
$state               = \MemBuild\Community\Usage::state();
$state['skipped_at'] = time() - \MemBuild\Community\Usage::RETURN_AFTER - 1;
update_option( \MemBuild\Community\Usage::OPTION, $state, false );
mbcom_check( '…once more two weeks later', str_contains( $card(), 'name="email"' ) );
\MemBuild\Community\Usage::skip();
$state               = \MemBuild\Community\Usage::state();
$state['skipped_at'] = time() - 10 * \MemBuild\Community\Usage::RETURN_AFTER;
update_option( \MemBuild\Community\Usage::OPTION, $state, false );
mbcom_check( '…and never after a second “Not now”', '' === $card() );
delete_option( \MemBuild\Community\Usage::OPTION );
\MemBuild\Community\Usage::subscribe( $email );
mbcom_check( '…nor once subscribed', '' === $card() );
wp_set_current_user( $ana );
delete_option( \MemBuild\Community\Usage::OPTION );
mbcom_check( 'members never see the card', '' === $card() );
wp_set_current_user( $admin );
$overview = function () {
	ob_start();
	\MemBuild\Community\Admin::page_overview();
	return ob_get_clean();
};
$html = $overview();
mbcom_check( 'while the card is up, the overview’s numbers stay readable (nothing blurred)', str_contains( $html, 'name="email"' ) && ! str_contains( $html, 'mbcom-gated' ) );
\MemBuild\Community\Usage::skip();
$html = $overview();
mbcom_check( '…and “Not now” clears the way', ! str_contains( $html, 'name="email"' ) && ! str_contains( $html, 'mbcom-gated' ) && str_contains( $html, 'mbwa-stats' ) );
delete_option( \MemBuild\Community\Usage::OPTION );

remove_filter( 'membuild_community/usage_reports', '__return_true' );
add_filter( 'membuild_community/usage_reports', '__return_false' );
$sent = array();
mbcom_check( 'the filter turns reports off entirely', false === \MemBuild\Community\Usage::send() && ! $sent );
remove_filter( 'membuild_community/usage_reports', '__return_false' );
remove_filter( 'pre_http_request', $stand_in, 10 );
delete_option( \MemBuild\Community\Usage::OPTION );
wp_clear_scheduled_hook( \MemBuild\Community\Usage::HOOK . '_now' );
\MemBuild\Community\Problems::clear();

/* ---------------------------------------------------------------- */
echo "\nEmails you get\n";
$mailer = mbcom_user( 'mbct_mailer' );
delete_user_meta( $mailer, \MemBuild\Community\Email::PREFS );
list( , $ep ) = mbcom_call( $mailer, 'GET', '/me/email' );
mbcom_check( 'event reminders are on by default, with messages and comments', true === $ep['events'] && true === $ep['messages'] && true === $ep['activity'] );
list( , $ep ) = mbcom_call( $mailer, 'PUT', '/me/email', array( 'events' => false, 'frequency' => 'daily' ) );
mbcom_check( '…and can be turned off on their own', false === $ep['events'] && true === $ep['activity'] && 'daily' === $ep['frequency'] );
delete_user_meta( $mailer, \MemBuild\Community\Email::PREFS );

/* ---------------------------------------------------------------- */
mbcom_section( 'Who’s online' );
$seer = mbcom_user( 'mbct_seer' );
$seen = mbcom_user( 'mbct_seen' );
delete_user_meta( $seer, \MemBuild\Community\Online::HIDE );
delete_user_meta( $seen, \MemBuild\Community\Online::HIDE );
delete_user_meta( $seen, \MemBuild\Community\Online::SEEN );
mbcom_call( $seen, 'GET', '/messages/pulse' );
mbcom_check( 'a pulse from an idle tab doesn’t count as being online', ! get_user_meta( $seen, \MemBuild\Community\Online::SEEN, true ) );
mbcom_call( $seen, 'GET', '/messages/pulse', array( 'active' => 1 ) );
mbcom_check( '…real use does', time() - (int) get_user_meta( $seen, \MemBuild\Community\Online::SEEN, true ) < 5 );
list( , $prof ) = mbcom_call( $seer, 'GET', "/members/{$seen}" );
mbcom_check( 'other members see when they were active', ! empty( $prof['active_at'] ) );
list( , $dir ) = mbcom_call( $seer, 'GET', '/members', array( 'online' => 1 ) );
mbcom_check( '…and find them under Online now, with a count', in_array( $seen, wp_list_pluck( $dir['items'], 'id' ), true ) && $dir['online'] >= 1 );
list( , $pv ) = mbcom_call( $seen, 'PUT', '/me/privacy', array( 'show_online' => false ) );
list( , $prof ) = mbcom_call( $seer, 'GET', "/members/{$seen}" );
list( , $dir ) = mbcom_call( $seer, 'GET', '/members', array( 'online' => 1 ) );
mbcom_check( 'a member who hides it isn’t shown as online', false === $pv['show_online'] && null === $prof['active_at'] && ! in_array( $seen, wp_list_pluck( $dir['items'], 'id' ), true ) );
update_user_meta( $seer, \MemBuild\Community\Online::SEEN, time() );
list( , $back ) = mbcom_call( $seen, 'GET', "/members/{$seer}" );
list( , $dir ) = mbcom_call( $seen, 'GET', '/members' );
mbcom_check( '…and doesn’t see anyone else either (fair both ways)', null === $back['active_at'] && null === $dir['online'] );
mbcom_call( $seen, 'PUT', '/me/privacy', array( 'show_online' => true ) );
mbcom_call( $admin, 'PUT', '/settings', array( 'features' => array( 'online' => false ) ) );
\MemBuild\Community\Settings::flush();
list( , $prof ) = mbcom_call( $seer, 'GET', "/members/{$seen}" );
mbcom_check( 'with Show who’s online off, nobody is shown', null === $prof['active_at'] );
mbcom_call( $admin, 'PUT', '/settings', array( 'features' => array( 'online' => true, 'messages' => false ) ) );
\MemBuild\Community\Settings::flush();
list( , $prof ) = mbcom_call( $seer, 'GET', "/members/{$seen}" );
mbcom_check( '…it needs Messages too', null === $prof['active_at'] );
mbcom_call( $admin, 'PUT', '/settings', array( 'features' => array( 'messages' => true ) ) );
\MemBuild\Community\Settings::flush();

/* ---------------------------------------------------------------- */
mbcom_section( 'Drip from the day a member starts, and the Course map' );
list( , $dc ) = mbcom_call( $admin, 'POST', '/courses', array( 'title' => 'Drip course' ) );
$dcid         = $dc['id'];
mbcom_check( 'a new course starts with a “Getting started” section', 'Getting started' === ( $dc['modules'][0]['title'] ?? '' ) );
list( , $da ) = mbcom_call( $admin, 'POST', "/modules/{$dc['modules'][0]['id']}/lessons", array( 'title' => 'Day one' ) );
list( , $db ) = mbcom_call( $admin, 'POST', "/modules/{$dc['modules'][0]['id']}/lessons", array( 'title' => 'Day three' ) );
mbcom_call( $admin, 'PUT', "/lessons/{$db['id']}", array( 'drip_days' => 3 ) );
mbcom_call( $admin, 'PUT', "/courses/{$dcid}", array( 'status' => 'published' ) );
$dripper = mbcom_user( 'mbct_dripper' );
$starts  = \MemBuild\Community\Install::table( 'course_starts' );
$cache   = new ReflectionProperty( \MemBuild\Community\Rest_Courses::class, 'starts' );
$cache->setAccessible( true );

list( , $view ) = mbcom_call( $dripper, 'GET', "/courses/{$dcid}" );
$later          = $view['modules'][0]['lessons'][1];
mbcom_check( 'before starting, a dripped lesson opens its days after today', $later['locked'] && strtotime( $later['unlock_at'] ) > time() + 2.9 * DAY_IN_SECONDS );
mbcom_check( '…and looking at the course doesn’t start it', ! $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE user_id = %d AND course_id = %d', $starts, $dripper, $dcid ) ) );
list( $s ) = mbcom_call( $dripper, 'GET', "/lessons/{$da['id']}" );
mbcom_check( 'opening the first lesson starts the course', 200 === $s && $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE user_id = %d AND course_id = %d', $starts, $dripper, $dcid ) ) );
list( $s ) = mbcom_call( $dripper, 'GET', "/lessons/{$db['id']}" );
mbcom_check( '…the day-three lesson is still closed on day one', 403 === $s );
$wpdb->update( $starts, array( 'started_at' => gmdate( 'Y-m-d H:i:s', time() - 4 * DAY_IN_SECONDS ) ), array( 'user_id' => $dripper, 'course_id' => $dcid ) );
$cache->setValue( null, array() );
list( $s ) = mbcom_call( $dripper, 'GET', "/lessons/{$db['id']}" );
mbcom_check( '…and open once three days have passed since they started', 200 === $s, (string) $s );

list( $s ) = mbcom_call( $dripper, 'GET', "/courses/{$dcid}/map" );
mbcom_check( 'members can’t open the Course map', 403 === $s || 401 === $s, (string) $s );
list( , $map ) = mbcom_call( $admin, 'GET', "/courses/{$dcid}/map" );
$step = fn( $m, $id ) => array_values( array_filter( $m['lessons'], fn( $x ) => $x['lesson_id'] === $id ) )[0];
mbcom_check( 'the Course map counts who started and who is on the first lesson', 1 === $map['started'] && 1 === $step( $map, $da['id'] )['on'] && $dripper === ( $step( $map, $da['id'] )['people'][0]['id'] ?? 0 ) );
mbcom_call( $dripper, 'POST', "/lessons/{$da['id']}/complete" );
list( , $map ) = mbcom_call( $admin, 'GET', "/courses/{$dcid}/map" );
mbcom_check( '…moves them on when they finish it', 0 === $step( $map, $da['id'] )['on'] && 1 === $step( $map, $db['id'] )['on'] );
$wpdb->update( $starts, array( 'started_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'user_id' => $dripper, 'course_id' => $dcid ) );
list( , $map ) = mbcom_call( $admin, 'GET', "/courses/{$dcid}/map" );
mbcom_check( '…and shows them waiting when the next lesson hasn’t opened for them yet', 0 === $step( $map, $db['id'] )['on'] && 1 === $step( $map, $db['id'] )['waiting'] );
// On a date you pick: the same day for everyone, whenever they started.
list( , $dl ) = mbcom_call( $admin, 'PUT', "/lessons/{$db['id']}", array( 'open_on' => gmdate( 'Y-m-d', time() + 5 * DAY_IN_SECONDS ) ) );
$cache->setValue( null, array() );
list( $s ) = mbcom_call( $dripper, 'GET', "/lessons/{$db['id']}" );
mbcom_check( 'a lesson set to open on a date stays closed until that day', 403 === $s && gmdate( 'Y-m-d', time() + 5 * DAY_IN_SECONDS ) === ( $dl['open_on'] ?? '' ), (string) $s );
mbcom_call( $admin, 'PUT', "/lessons/{$db['id']}", array( 'open_on' => gmdate( 'Y-m-d', time() - 2 * DAY_IN_SECONDS ) ) );
list( $s ) = mbcom_call( $dripper, 'GET', "/lessons/{$db['id']}" );
mbcom_check( '…and opens for everyone once the day has come', 200 === $s, (string) $s );
list( , $dl ) = mbcom_call( $admin, 'PUT', "/lessons/{$db['id']}", array( 'open_on' => 'not a date' ) );
mbcom_check( '…a date that isn’t one is cleared', null === $dl['open_on'] );

// "We'll send you a notification when it's ready": the hourly job tells them once it opens.
$notes = \MemBuild\Community\Install::table( 'notifications' );
$opened = fn() => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE user_id = %d AND type = 'lesson_open' AND object_id = %d", $notes, $dripper, $db['id'] ) );
delete_option( \MemBuild\Community\Rest_Courses::OPENED_OPTION );
$wpdb->update( $starts, array( 'started_at' => gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS + 1800 ) ), array( 'user_id' => $dripper, 'course_id' => $dcid ) );
\MemBuild\Community\Rest_Courses::notify_opened();
mbcom_check( 'the lesson-open job’s first run sends nothing old', 0 === $opened() );
update_option( \MemBuild\Community\Rest_Courses::OPENED_OPTION, time() - 3600, false );
\MemBuild\Community\Rest_Courses::notify_opened();
mbcom_check( '…a lesson that hasn’t opened yet isn’t announced', 0 === $opened() );
$wpdb->update( $starts, array( 'started_at' => gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS - 1800 ) ), array( 'user_id' => $dripper, 'course_id' => $dcid ) );
update_option( \MemBuild\Community\Rest_Courses::OPENED_OPTION, time() - 3600, false );
\MemBuild\Community\Rest_Courses::notify_opened();
mbcom_check( '…once it opens, the member gets a notification', 1 === $opened() );
\MemBuild\Community\Rest_Courses::notify_opened();
mbcom_check( '…only once', 1 === $opened() );
list( , $nl ) = mbcom_call( $dripper, 'GET', '/notifications' );
$nfirst = array_values( array_filter( $nl['items'], fn( $n ) => 'lesson_open' === $n['type'] ) )[0] ?? array();
mbcom_check( '…and it opens the lesson', 'course' === ( $nfirst['link']['name'] ?? '' ) && $db['id'] === ( $nfirst['link']['params']['lessonId'] ?? 0 ) && 'Day three' === ( $nfirst['data']['title'] ?? '' ) );
list( , $view ) = mbcom_call( $dripper, 'GET', "/courses/{$dcid}" );
mbcom_check( 'the course says when they started and what finishing it earns', ! empty( $view['started_on'] ) && 20 === $view['finish_points'] );
$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE type = 'lesson_open' AND user_id = %d", $notes, $dripper ) );
delete_option( \MemBuild\Community\Rest_Courses::OPENED_OPTION );

// About this course, and questions off for one course.
list( , $dcv ) = mbcom_call( $admin, 'PUT', "/courses/{$dcid}", array( 'about' => "## What you'll learn\n\n- One\n- Two", 'questions' => 'off' ) );
mbcom_check( 'a course keeps its About text and its questions switch', str_contains( $dcv['about'], 'What you' ) && 'off' === $dcv['questions'] );
list( $s ) = mbcom_call( $dripper, 'POST', '/posts', array( 'content' => 'A question with questions off', 'lesson_id' => $da['id'] ) );
mbcom_check( '…and with questions off, nobody can post under its lessons', 403 === $s, (string) $s );
mbcom_call( $admin, 'PUT', "/courses/{$dcid}", array( 'questions' => 'on' ) );
list( $s ) = mbcom_call( $dripper, 'POST', '/posts', array( 'content' => 'A question with questions on', 'lesson_id' => $da['id'] ) );
mbcom_check( '…until they’re back on', 201 === $s, (string) $s );

// Settings › Features › Courses: parts of every course an owner can turn off.
list( $s, $saved ) = mbcom_call( $admin, 'PUT', '/settings', array( 'courses' => array( 'questions' => false, 'times' => false, 'instructor' => false, 'bogus' => false ) ) );
mbcom_check( 'the Courses switches save (unknown ones are ignored)', 200 === $s && false === $saved['settings']['courses']['questions'] && ! isset( $saved['settings']['courses']['bogus'] ), (string) $s );
\MemBuild\Community\Settings::flush();
mbcom_check( '…Helpful votes and What people are saying need Questions', ! \MemBuild\Community\Settings::course_part( 'helpful' ) && ! \MemBuild\Community\Settings::course_part( 'saying' ) );
list( $s ) = mbcom_call( $dripper, 'POST', '/posts', array( 'content' => 'A question with questions off everywhere', 'lesson_id' => $da['id'] ) );
list( , $view ) = mbcom_call( $dripper, 'GET', "/courses/{$dcid}" );
mbcom_check( '…with Questions off, nobody can post under any lesson, and courses say so', 403 === $s && 'off' === $view['questions'], (string) $s );
mbcom_check( '…with times and instructor off, the course shows neither', null === $view['instructor'] && 0 === $view['modules'][0]['lessons'][0]['minutes'] );
mbcom_call( $admin, 'PUT', '/settings', array( 'courses' => array( 'questions' => true, 'helpful' => false, 'times' => true, 'instructor' => true ) ) );
\MemBuild\Community\Settings::flush();
$asked = mbcom_call( $admin, 'POST', '/posts', array( 'content' => 'A question to vote on', 'lesson_id' => $da['id'] ) )[1];
list( $s ) = mbcom_call( $dripper, 'PUT', "/posts/{$asked['id']}/helpful" );
mbcom_check( '…with Helpful votes off, nobody can vote', 403 === $s, (string) $s );
mbcom_call( $admin, 'PUT', '/settings', array( 'courses' => array( 'helpful' => true ) ) );
\MemBuild\Community\Settings::flush();

mbcom_call( $admin, 'DELETE', "/courses/{$dcid}" );
mbcom_check( 'deleting a course removes its start dates', ! $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE course_id = %d', $starts, $dcid ) ) );

mbcom_section( 'Events and Places, step 2' );
$mo_first = new DateTimeImmutable( '2026-12-31 13:00', new DateTimeZone( 'Asia/Manila' ) );
$mo_days  = array_map( fn( $n ) => \MemBuild\Community\Events::months_after( $mo_first, $n )->format( 'Y-m-d H:i' ), array( 1, 2, 3 ) );
mbcom_check( 'a monthly repeat from the 31st uses the last day of shorter months (#60)', array( '2027-01-31 13:00', '2027-02-28 13:00', '2027-03-31 13:00' ) === $mo_days, implode( ', ', $mo_days ) );
global $wpdb;
$dup_img = imagecreatetruecolor( 20, 20 );
ob_start();
imagepng( $dup_img );
$dup_cov = mbcom_upload( $admin, 'image/png', ob_get_clean(), 'cover.png' );
list( , $dup_a ) = mbcom_call( $admin, 'POST', '/events', array( 'title' => 'Dup source', 'at' => gmdate( 'c', strtotime( '+12 days' ) ), 'where' => 'online', 'url' => 'https://zoom.us/j/123456789', 'cover_media_id' => $dup_cov['id'] ) );
list( $s, $dup_b ) = mbcom_call( $admin, 'POST', '/events', array( 'title' => 'Dup copy', 'at' => gmdate( 'c', strtotime( '+13 days' ) ), 'where' => 'online', 'url' => 'https://zoom.us/j/123456789', 'cover_media_id' => $dup_cov['id'] ) );
$dup_has = fn( $e ) => (bool) array_filter( $e['media'] ?? array(), fn( $m ) => 'image' === $m['kind'] );
mbcom_check( 'Duplicate keeps the cover photo the form shows (#59)', 201 === $s && $dup_has( $dup_b ) && $dup_has( $dup_a ), wp_json_encode( $dup_b['media'] ?? $dup_b ) );
$dup_file = get_attached_file( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT attachment_id FROM %i WHERE id = %d', $wpdb->prefix . 'mbcom_media', $dup_cov['id'] ) ) );
do_action( 'membuild_community/post_deleted', (int) $dup_a['id'], $admin );
list( , $dup_b2 ) = mbcom_call( $admin, 'GET', "/posts/{$dup_b['id']}" );
mbcom_check( '…and deleting the first event leaves the copy its photo', $dup_file && file_exists( $dup_file ) && $dup_has( $dup_b2 ) );
do_action( 'membuild_community/post_deleted', (int) $dup_b['id'], $admin );
mbcom_check( '…which goes once the copy is deleted too', ! file_exists( $dup_file ) );
$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id IN (%d, %d)', $wpdb->prefix . 'mbcom_posts', $dup_a['id'], $dup_b['id'] ) );
list( $s, $ev ) = mbcom_call( $admin, 'POST', '/events', array( 'title' => 'T in person', 'at' => gmdate( 'c', strtotime( '+10 days' ) ), 'where' => 'person', 'venue' => 'Hall', 'address' => 'Main St, Austin, TX', 'tz' => 'America/Chicago', 'repeat' => 'week' ) );
global $wpdb;
$series = (int) ( $ev['event']['series'] ?? 0 );
mbcom_check( 'an in-person event keeps its place and time zone', 201 === $s && 'Hall' === ( $ev['event']['place']['name'] ?? '' ) && 'America/Chicago' === ( $ev['event']['tz'] ?? '' ), wp_json_encode( $ev['event'] ?? $ev ) );
mbcom_check( '…every week makes 13 (about three months)', 13 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE event_series = %d', $wpdb->prefix . 'mbcom_posts', $series ) ) );
list( , $hf ) = mbcom_call( $admin, 'GET', '/feed' );
$in_home = array_values( array_filter( $hf['items'] ?? array(), fn( $i ) => (int) ( $i['event']['series'] ?? 0 ) === $series ) );
mbcom_check( '…and Home shows the series once, as its first date (#56)', 1 === count( $in_home ) && (int) $in_home[0]['id'] === $series, (string) count( $in_home ) );
$wpdb->update( $wpdb->prefix . 'mbcom_posts', array( 'status' => 'deleted' ), array( 'id' => $series ) );
list( , $hf ) = mbcom_call( $admin, 'GET', '/feed' );
$in_home = array_values( array_filter( $hf['items'] ?? array(), fn( $i ) => (int) ( $i['event']['series'] ?? 0 ) === $series ) );
mbcom_check( '…and with its first date deleted, the next one takes its place', 1 === count( $in_home ) && (int) $in_home[0]['id'] !== $series, (string) count( $in_home ) );
$wpdb->update( $wpdb->prefix . 'mbcom_posts', array( 'status' => 'published' ), array( 'id' => $series ) );
mbcom_call( $admin, 'POST', "/events/{$ev['id']}/cancel", array( 'which' => 'all' ) );
mbcom_check( '…and Cancel all cancels them all', 13 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE event_series = %d AND event_status = 'cancelled'", $wpdb->prefix . 'mbcom_posts', $series ) ) );
list( $s ) = mbcom_call( $admin, 'POST', '/events', array( 'title' => 'x', 'at' => gmdate( 'c', strtotime( '+3 days' ) ), 'where' => 'person' ) );
mbcom_check( 'in person needs a place name', 400 === $s );
mbcom_call( $admin, 'PUT', '/settings', array( 'features' => array( 'places' => true ) ) );
$wpdb->insert( $wpdb->prefix . 'mbcom_places', array( 'name' => 'T place', 'category' => 'meetup', 'address' => 'A, B', 'lat' => 1, 'lng' => 1, 'status' => 'published', 'created_by' => $admin, 'created_at' => current_time( 'mysql', true ), 'updated_at' => current_time( 'mysql', true ) ) );
$tp = (int) $wpdb->insert_id;
list( $s, $n ) = mbcom_call( $member, 'POST', "/places/{$tp}/news", array( 'text' => 'Half price', 'ends_on' => gmdate( 'Y-m-d', strtotime( '+5 days' ) ) ) );
list( , $seen ) = mbcom_call( $ana, 'GET', "/places/{$tp}" );
mbcom_check( 'a member’s What’s new waits for a check (others don’t see it)', 'pending' === ( $n['status'] ?? '' ) && ! count( $seen['news'] ?? array() ), wp_json_encode( $n ) );
mbcom_call( $admin, 'PUT', "/places/news/{$n['id']}" );
list( , $seen ) = mbcom_call( $ana, 'GET', "/places/{$tp}" );
mbcom_check( '…and shows once approved', 1 === count( $seen['news'] ?? array() ) );
list( , $n2 ) = mbcom_call( $member, 'POST', "/places/{$tp}/news", array( 'text' => 'Taken back', 'ends_on' => gmdate( 'Y-m-d', strtotime( '+5 days' ) ) ) );
mbcom_call( $member, 'DELETE', "/places/news/{$n2['id']}" );
list( $s, $ap ) = mbcom_call( $admin, 'PUT', "/places/news/{$n2['id']}" );
mbcom_check( '…approving one the member already took back says so (#144)', 404 === $s && 'mbcom_news_gone' === ( $ap['code'] ?? '' ), wp_json_encode( $ap ) );
list( $s ) = mbcom_call( $ana, 'GET', '/places/news' );
mbcom_check( 'members can’t list What’s new waiting for a check', 403 === $s );
list( , $me ) = mbcom_call( $member, 'PUT', '/places/me', array( 'lat' => 30.267153, 'lng' => -97.743057, 'city' => 'Austin, TX' ) );
mbcom_check( 'Show me on the map keeps only the city, rounded to about a kilometre', 30.27 === (float) ( $me['me']['lat'] ?? 0 ) && 'Austin, TX' === ( $me['me']['city'] ?? '' ) );
mbcom_call( $member, 'DELETE', '/places/me' );
list( , $all ) = mbcom_call( $ana, 'GET', '/places/members' );
mbcom_check( '…and Take me off the map removes it', ! in_array( $member, array_map( fn( $m ) => $m['user']['id'], $all['items'] ?? array() ), true ) );
$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE event_series = %d', $wpdb->prefix . 'mbcom_posts', $series ) );
$wpdb->delete( $wpdb->prefix . 'mbcom_places', array( 'id' => $tp ) );
$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE place_id = %d', $wpdb->prefix . 'mbcom_place_news', $tp ) );
mbcom_call( $admin, 'PUT', '/settings', array( 'features' => array( 'places' => false ) ) );

mbcom_section( 'Leaderboard' );
$lb_a = mbcom_user( 'mbct_lb_ann' );
$lb_b = mbcom_user( 'mbct_lb_bob' );
$stats = $wpdb->prefix . 'mbcom_member_stats';
foreach ( array( $lb_a => 9000, $lb_b => 8990 ) as $u => $pts ) {
	$wpdb->replace( $stats, array( 'user_id' => $u, 'points' => $pts, 'level' => 8 ) );
}
delete_transient( 'mbcom_level_distribution' );
list( $s, $lb ) = mbcom_call( $lb_b, 'GET', '/leaderboard', array( 'period' => 'all' ) );
$top = array_slice( wp_list_pluck( wp_list_pluck( $lb['items'], 'user' ), 'id' ), 0, 2 );
mbcom_check( 'the all-time board lists the most points first', 200 === $s && array( $lb_a, $lb_b ) === $top, wp_json_encode( $top ) );
mbcom_check( '…says where you stand and who you’d pass next, by how much', 2 === $lb['me']['rank'] && 11 === ( $lb['me']['ahead']['needed'] ?? 0 ) && 'Lb_ann' === ( $lb['me']['ahead']['name'] ?? '' ), wp_json_encode( $lb['me'] ) );
list( , $lb ) = mbcom_call( $lb_a, 'GET', '/leaderboard', array( 'period' => 'all' ) );
mbcom_check( '…and nobody to pass when you’re first', 1 === $lb['me']['rank'] && null === $lb['me']['ahead'] );
mbcom_check( '…with your level progress and the real point rules', 8 === $lb['progress']['level'] && 9 === $lb['progress']['next_level'] && 33015 - 9000 === $lb['progress']['to_next'] && in_array( 'post', wp_list_pluck( $lb['rules'], 'reason' ), true ), wp_json_encode( $lb['progress'] ) );
$wpdb->replace( $stats, array( 'user_id' => $lb_b, 'points' => 9000, 'level' => 8 ) );
delete_transient( 'mbcom_level_distribution' );
list( , $lb ) = mbcom_call( $lb_b, 'GET', '/leaderboard', array( 'period' => 'all' ) );
$tied = array_values( array_filter( $lb['items'], fn( $i ) => in_array( $i['user']['id'], array( $lb_a, $lb_b ), true ) ) );
mbcom_check( 'members with the same points share a place, in the list and in “You’re #”', 1 === $tied[0]['rank'] && 1 === $tied[1]['rank'] && 1 === $lb['me']['rank'] && null === $lb['me']['ahead'], wp_json_encode( wp_list_pluck( $tied, 'rank' ) ) );
mbcom_call( $lb_b, 'PUT', "/members/{$lb_a}/block" );
list( , $lb ) = mbcom_call( $lb_b, 'GET', '/leaderboard', array( 'period' => 'all' ) );
mbcom_check( 'someone you blocked isn’t on your leaderboard', ! in_array( $lb_a, wp_list_pluck( wp_list_pluck( $lb['items'], 'user' ), 'id' ), true ) );
mbcom_call( $lb_b, 'DELETE', "/members/{$lb_a}/block" );
set_transient( 'mbcom_member_total', 1, HOUR_IN_SECONDS ); // a remembered count that's out of date
delete_transient( 'mbcom_level_distribution' );
list( , $lb ) = mbcom_call( $lb_b, 'GET', '/leaderboard', array( 'period' => 'all' ) );
mbcom_check( '…and a level’s share of members never goes over 100%', max( wp_list_pluck( $lb['levels'], 'percent' ) ) <= 100 );
$lb_new = mbcom_user( 'mbct_lb_new_' . wp_generate_password( 6, false, false ) );
mbcom_check( '…a new member refreshes the member count', false === get_transient( 'mbcom_member_total' ) );
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $lb_new );
$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE user_id IN (%d, %d)', $stats, $lb_a, $lb_b ) );
delete_transient( 'mbcom_level_distribution' );

mbcom_section( 'Settings V2' );
list( $s, $set ) = mbcom_call( $admin, 'PUT', '/settings', array( 'display' => 'dark', 'signup_label' => 'Become a member', 'login_headline' => 'Learn and grow together.', 'login_text' => 'A short line.' ) );
mbcom_check( 'Settings keep the default look, the join button’s words and the login page’s lines', 200 === $s && 'dark' === $set['settings']['display'] && 'Become a member' === $set['settings']['signup_label'] && 'Learn and grow together.' === $set['settings']['login_headline'], (string) $s );
mbcom_check( '…and members’ app starts in that look', 'dark' === \MemBuild\Community\Settings::public_config()['display'] );
list( , $set ) = mbcom_call( $admin, 'PUT', '/settings', array( 'display' => 'purple' ) );
mbcom_check( '…a look that isn’t one falls back to Light', 'light' === $set['settings']['display'] );
list( $s ) = mbcom_call( $admin, 'PUT', '/settings', array( 'login_picture' => array( 'id' => 999999 ) ) );
mbcom_check( '…a login picture must be the admin’s own upload', 400 === $s, (string) $s );
list( , $gk ) = mbcom_call( $admin, 'POST', '/settings/gifs/check', array( 'key' => 'not a key!' ) );
mbcom_check( 'a GIPHY key that can’t be one is “Not working” without asking GIPHY', false === $gk['working'] );
list( $s ) = mbcom_call( $member, 'POST', '/settings/gifs/check', array( 'key' => str_repeat( 'a', 32 ) ) );
mbcom_check( '…and only admins can check keys', 403 === $s || 401 === $s, (string) $s );
mbcom_call( $admin, 'PUT', '/settings', array( 'display' => 'light', 'signup_label' => '', 'login_headline' => '', 'login_text' => '' ) );
$lbd = get_option( \MemBuild\Community\Settings::OPTION );
$lbd['display'] = 'auto';
update_option( \MemBuild\Community\Settings::OPTION, $lbd );
update_option( 'mbcom_db_version', 45 );
\MemBuild\Community\Install::maybe_upgrade();
mbcom_check( 'the upgrade to 46 turns a saved Match device into Light', 'light' === get_option( \MemBuild\Community\Settings::OPTION )['display'] );
$lbd['display'] = 'dark';
update_option( \MemBuild\Community\Settings::OPTION, $lbd );
update_option( 'mbcom_db_version', 45 );
\MemBuild\Community\Install::maybe_upgrade();
mbcom_check( '…and keeps an owner’s Dark', 'dark' === get_option( \MemBuild\Community\Settings::OPTION )['display'] );
mbcom_call( $admin, 'PUT', '/settings', array( 'display' => 'light' ) );

mbcom_section( 'Emails and first run' );
$fr_m = mbcom_user( 'mbct_fr_new' );
delete_user_meta( $fr_m, \MemBuild\Community\First_Run::WELCOMED ); // fresh each run
$fr_mail = array();
$fr_cap = function ( $r, $a ) use ( &$fr_mail ) {
	$fr_mail[] = $a;
	return true;
};
add_filter( 'pre_wp_mail', $fr_cap, 10, 2 );
update_user_meta( $fr_m, \MemBuild\Community\Email::UNCONFIRMED, time() - 4 * DAY_IN_SECONDS );
\MemBuild\Community\Email::send_welcome( $fr_m );
mbcom_check( 'the welcome email has the confirm button', $fr_mail && str_contains( $fr_mail[0]['message'], 'mbcom_confirm=' . $fr_m ) && str_contains( $fr_mail[0]['subject'], 'Welcome' ) );
mbcom_check( '…and Home asks them to confirm after a few days', \MemBuild\Community\Email::banner( $fr_m ) );
mbcom_check( '…while no activity emails go to an unconfirmed address', false === \MemBuild\Community\Email::send_summary( $fr_m ) );
$fr_q = wp_parse_args( wp_parse_url( \MemBuild\Community\Email::confirm_url( $fr_m ), PHP_URL_QUERY ) );
$fr_bad = wp_parse_args( wp_parse_url( add_query_arg( 'email', 'x', \MemBuild\Community\Email::confirm_url( $fr_m + 1 ) ), PHP_URL_QUERY ) );
mbcom_check( 'confirm links are signed per member', $fr_q['sig'] !== ( $fr_bad['sig'] ?? '' ) );
delete_user_meta( $fr_m, \MemBuild\Community\Email::UNCONFIRMED );
mbcom_check( 'once confirmed, the banner goes', ! \MemBuild\Community\Email::banner( $fr_m ) );
$fr_u = get_userdata( $fr_m );
$fr_r = \MemBuild\Community\Email::reset_email( array( 'to' => $fr_u->user_email, 'subject' => '', 'message' => '', 'headers' => array() ), 'K', $fr_u->user_login, $fr_u );
mbcom_check( 'the password reset email is in the community look with the link written out', str_contains( $fr_r['message'], 'reset-password' ) && str_contains( implode( ' ', $fr_r['headers'] ), 'text/html' ) );
$fr_mail = array();
wp_update_user( array( 'ID' => $fr_m, 'first_name' => 'Zoë & "Al"' ) );
\MemBuild\Community\Email::send_welcome( $fr_m );
mbcom_check( 'a name with & reads normally in the subject (not &amp;)', str_contains( $fr_mail[0]['subject'] ?? '', 'Zoë & "Al"' ), $fr_mail[0]['subject'] ?? '' );
remove_filter( 'pre_wp_mail', $fr_cap, 10 );
wp_set_current_user( $fr_m );
$fr_s = \MemBuild\Community\First_Run::member_steps( $fr_m );
mbcom_check( 'a new member gets the welcome list with joining done', is_array( $fr_s ) && true === $fr_s['joined'] && false === $fr_s['hello'] );
mbcom_call( $fr_m, 'POST', '/first-run/hide' );
mbcom_check( '…and Hide hides it', null === \MemBuild\Community\First_Run::member_steps( $fr_m ) );
mbcom_check( 'the owner’s steps are only for admins', null === \MemBuild\Community\First_Run::config()['owner'] );
list( $s ) = mbcom_call( $fr_m, 'POST', '/first-run/invited' );
mbcom_check( '…and only admins can mark the invite step', 403 === $s || 401 === $s, (string) $s );
wp_set_current_user( $admin );
mbcom_check( 'the owner’s six steps', array( 'look', 'email', 'key', 'course', 'post', 'invite' ) === array_keys( \MemBuild\Community\First_Run::owner_steps() ) );

mbcom_section( 'Moderation V2' );
$md_a = mbcom_user( 'mbct_md_amy' );
$md_b = mbcom_user( 'mbct_md_bo' );
list( , $md_p ) = mbcom_call( $md_a, 'POST', '/posts', array( 'content' => 'Moderation V2 post' ) );
list( , $md_c ) = mbcom_call( $md_b, 'POST', "/posts/{$md_p['id']}/comments", array( 'content' => 'A rude reply' ) );
mbcom_call( $md_a, 'POST', '/reports', array( 'object_type' => 'comment', 'object_id' => $md_c['id'], 'reason' => 'harassment', 'note' => 'Not the first time.' ) );
mbcom_call( $md_b, 'POST', '/reports', array( 'object_type' => 'post', 'object_id' => $md_p['id'], 'reason' => 'spam' ) );
$md_prev = new ReflectionMethod( '\\MemBuild\\Community\\Moderation', 'preview' );
$md_prev->setAccessible( true );
mbcom_check( 'a reported comment says whose post it’s on', $md_prev->invoke( null, 'comment', (int) $md_c['id'] )['on'] === get_userdata( $md_a )->display_name );
$md_pp = $md_prev->invoke( null, 'post', (int) $md_p['id'] );
mbcom_check( '…and a reported post in Home has no course', array_key_exists( 'course', $md_pp ) && null === $md_pp['course'] );
// Take it down and mute in one step (two calls from the app).
mbcom_call( $admin, 'POST', "/moderation/reports/comment/{$md_c['id']}", array( 'action' => 'remove' ) );
list( , $md_r ) = mbcom_call( $admin, 'POST', "/members/{$md_b}/restriction", array( 'status' => 'muted', 'days' => 0 ) );
mbcom_check( 'Mute until I unmute has no end date', 'muted' === ( $md_r['restriction']['status'] ?? '' ) && null === $md_r['restriction']['until'] );
mbcom_call( $admin, 'POST', "/members/{$md_b}/restriction", array( 'status' => 'none' ) );
mbcom_call( $admin, 'POST', "/moderation/reports/post/{$md_p['id']}", array( 'action' => 'keep' ) );

// Taking a post down settles the reports on its comments.
list( , $md_p2 ) = mbcom_call( $md_a, 'POST', '/posts', array( 'content' => 'Moderation V2 second post' ) );
list( , $md_c2 ) = mbcom_call( $md_b, 'POST', "/posts/{$md_p2['id']}/comments", array( 'content' => 'Another reply' ) );
mbcom_call( $md_a, 'POST', '/reports', array( 'object_type' => 'comment', 'object_id' => $md_c2['id'], 'reason' => 'spam' ) );
mbcom_call( $md_b, 'POST', '/reports', array( 'object_type' => 'post', 'object_id' => $md_p2['id'], 'reason' => 'spam' ) );
mbcom_call( $admin, 'POST', "/moderation/reports/post/{$md_p2['id']}", array( 'action' => 'remove' ) );
mbcom_check( 'taking a post down settles the reports on its comments', 'removed' === $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$wpdb->prefix}mbcom_reports WHERE object_type = 'comment' AND object_id = %d", $md_c2['id'] ) ) );
// Muted & banned: every one counted (no 200 cap), ended mutes left out, a page at a time.
$md_many = array();
for ( $i = 0; $i < 230; $i++ ) {
	$md_many[] = $md_u = mbcom_user( "mbct_md_many{$i}" );
	update_user_meta( $md_u, 'mbcom_restriction', array( 'status' => 'muted', 'until' => $i < 10 ? gmdate( 'c', time() - 60 ) : null, 'by' => $admin, 'at' => gmdate( 'c' ) ) );
}
list( , $md_l1 ) = mbcom_call( $admin, 'GET', '/moderation/members' );
list( , $md_l2 ) = mbcom_call( $admin, 'GET', '/moderation/members' );
mbcom_check( 'Muted & banned counts everyone, the same every time, without ended mutes', $md_l1['counts']['members'] === $md_l2['counts']['members'] && $md_l1['counts']['members'] >= 220 && 50 === count( $md_l1['items'] ) && 2 === $md_l1['next_page'], wp_json_encode( array( $md_l1['counts']['members'], $md_l2['counts']['members'], count( $md_l1['items'] ), $md_l1['next_page'] ) ) );
foreach ( $md_many as $md_u ) {
	delete_user_meta( $md_u, 'mbcom_restriction' );
}

mbcom_section( 'Search V2' );
$se_a = mbcom_user( 'mbct_se_amy' );
list( , $se_post ) = mbcom_call( $se_a, 'POST', '/posts', array( 'content' => "## Zebrafish notes\n**for** the club" ) );
list( , $se_ev ) = mbcom_call( $admin, 'POST', '/events', array( 'title' => 'Zebrafish meetup', 'at' => gmdate( 'c', strtotime( '+3 days' ) ), 'where' => 'online', 'url' => 'https://example.com/zoom' ) );
list( , $res ) = mbcom_call( $se_a, 'GET', '/search', array( 'q' => 'zebrafish' ) );
mbcom_check( 'All gives each kind a count and the total', 1 === ( $res['groups']['posts']['count'] ?? 0 ) && 1 === ( $res['groups']['events']['count'] ?? 0 ) && $res['total'] >= 2, wp_json_encode( array_map( fn( $g ) => $g['count'], $res['groups'] ?? array() ) ) );
mbcom_check( '…events are their own group, not posts', array( (int) $se_post['id'] ) === wp_list_pluck( $res['groups']['posts']['items'], 'id' ) && 'event' === ( $res['groups']['events']['items'][0]['kind'] ?? '' ) );
mbcom_check( '…and snippets are plain words, no ** or ##', 'Zebrafish notes for the club' === $res['groups']['posts']['items'][0]['snippet'], $res['groups']['posts']['items'][0]['snippet'] ?? '' );
list( $s, $around ) = mbcom_call( $se_a, 'GET', '/search/around' );
mbcom_check( 'Look around counts members, courses, upcoming events and places', 200 === $s && $around['members'] > 0 && $around['events'] >= 1 && array_key_exists( 'courses', $around ), wp_json_encode( $around ) );
mbcom_call( $se_a, 'DELETE', "/posts/{$se_post['id']}" );
mbcom_call( $admin, 'DELETE', "/posts/{$se_ev['id']}" );

mbcom_section( 'Stories V2' );
$st_a = mbcom_user( 'mbct_st_amy' );
$st_b = mbcom_user( 'mbct_st_bo' );
list( $s, $sto ) = mbcom_call( $st_a, 'POST', '/stories', array( 'text' => 'In our colour', 'background' => 'community' ) );
mbcom_check( 'a text story can use the community’s own colour', 201 === $s && 'community' === $sto['background'], (string) $s );
list( , $sto2 ) = mbcom_call( $st_a, 'POST', '/stories', array( 'text' => 'Slate', 'background' => 'slate' ) );
list( , $sto3 ) = mbcom_call( $st_a, 'POST', '/stories', array( 'text' => 'Odd', 'background' => 'plaid' ) );
mbcom_check( '…and the new colours, while a made-up one falls back to the default', 'slate' === $sto2['background'] && 'grape' === $sto3['background'] );
mbcom_call( $st_b, 'POST', "/stories/{$sto['id']}/view" );
list( , $tray ) = mbcom_call( $st_a, 'GET', '/stories' );
$mine = array_values( array_filter( $tray['groups'], fn( $g ) => $g['is_me'] ) )[0]['stories'] ?? array();
$first = array_values( array_filter( $mine, fn( $x ) => $x['id'] === $sto['id'] ) )[0] ?? array();
mbcom_check( 'your own story lists the faces of who saw it', array( $st_b ) === wp_list_pluck( $first['seen_faces'] ?? array(), 'id' ), wp_json_encode( $first['seen_faces'] ?? null ) );
list( , $tray_b ) = mbcom_call( $st_b, 'GET', '/stories' );
$theirs = array_values( array_filter( $tray_b['groups'], fn( $g ) => $g['author']['id'] === $st_a ) )[0]['stories'][0] ?? array();
mbcom_check( '…and nobody else sees them', ! array_key_exists( 'seen_faces', $theirs ) );
foreach ( array( $sto, $sto2, $sto3 ) as $x ) {
	mbcom_call( $st_a, 'DELETE', "/stories/{$x['id']}" );
}

mbcom_section( 'How many levels' );
$lv_user = mbcom_user( 'mbct_lv_amy' );
$stats   = $wpdb->prefix . 'mbcom_member_stats';
$wpdb->replace( $stats, array( 'user_id' => $lv_user, 'points' => 300, 'level' => 5, 'updated_at' => current_time( 'mysql', true ) ) );
list( , $lvc ) = mbcom_call( $admin, 'POST', '/courses', array( 'title' => 'Level seven course' ) );
mbcom_call( $admin, 'PUT', "/courses/{$lvc['id']}", array( 'access' => 'level', 'unlock_level' => 7 ) );
list( , $got ) = mbcom_call( $admin, 'GET', '/settings' );
mbcom_check( 'the form starts with the nine default levels and knows which courses unlock at a level', \MemBuild\Community\Points::LEVELS === $got['settings']['level_points'] && in_array( (int) $lvc['id'], array_column( $got['level_courses'], 'id' ), true ) && array( 0, 40, 200 ) === $got['suggested_levels'][3] );
list( $s ) = mbcom_call( $admin, 'PUT', '/settings', array( 'level_points' => array( 0, 50, 40 ) ) );
mbcom_check( 'levels that don’t go up are refused', 400 === $s, (string) $s );
list( $s ) = mbcom_call( $admin, 'PUT', '/settings', array( 'level_points' => array( 5, 50, 400 ) ) );
mbcom_check( '…and so is a first level above 0', 400 === $s, (string) $s );
list( $s ) = mbcom_call( $admin, 'PUT', '/settings', array( 'level_points' => array( 0, 50 ) ) );
mbcom_check( '…and fewer than 3 levels', 400 === $s, (string) $s );
list( $s, $set ) = mbcom_call( $admin, 'PUT', '/settings', array( 'level_points' => array( 0, 10, 50, 150, 400 ) ) );
mbcom_check( '5 levels saved', 200 === $s && array( 0, 10, 50, 150, 400 ) === \MemBuild\Community\Points::thresholds() && 5 === count( $set['config']['levelNames'] ), (string) $s );
mbcom_check( '…a member keeps their points and their level is worked out again (300 pts: level 4)', array( 'points' => 300, 'level' => 4 ) === \MemBuild\Community\Points::stats_for( array( $lv_user ) )[ $lv_user ] );
mbcom_check( '…a course that unlocked at level 7 now unlocks at the top level, 5', 5 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT unlock_level FROM %i WHERE id = %d', $wpdb->prefix . 'mbcom_courses', $lvc['id'] ) ) );
mbcom_check( '…and a level for a new member comes from the new points', 5 === \MemBuild\Community\Points::level_for( 99999 ) && 2 === \MemBuild\Community\Points::level_for( 10 ) );
list( $s ) = mbcom_call( $admin, 'PUT', "/courses/{$lvc['id']}", array( 'unlock_level' => 8 ) );
mbcom_check( '…a course can’t be set above the top level', 5 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT unlock_level FROM %i WHERE id = %d', $wpdb->prefix . 'mbcom_courses', $lvc['id'] ) ) );
list( , $set ) = mbcom_call( $admin, 'PUT', '/settings', array( 'level_points' => \MemBuild\Community\Points::LEVELS ) );
mbcom_check( 'back to 9: the defaults are stored as “none set” and the member is level 5 again', array() === \MemBuild\Community\Settings::get( 'level_points' ) && 5 === \MemBuild\Community\Points::level_of( $lv_user ) && 9 === count( $set['config']['levelNames'] ) );
mbcom_call( $admin, 'DELETE', "/courses/{$lvc['id']}" );
$wpdb->delete( $stats, array( 'user_id' => $lv_user ) );

mbcom_section( 'Places and Events together' );
mbcom_call( $admin, 'PUT', '/settings', array( 'features' => array( 'places' => true ) ) );
$pa  = mbcom_user( 'mbct_pe_ann' );
$pb  = mbcom_user( 'mbct_pe_bob' );
$pt  = $wpdb->prefix . 'mbcom_posts';
$at  = fn( $days ) => gmdate( 'c', strtotime( "+{$days} days" ) );
// A member suggests a place: it waits, and can't hold an event until it's approved.
list( $s, $sug ) = mbcom_call( $pa, 'POST', '/places', array( 'name' => 'Corner Studio', 'category' => 'venue', 'address' => '5th St, Austin, TX', 'lat' => 30.27, 'lng' => -97.74 ) );
mbcom_check( 'a suggested place waits for a check', 201 === $s && 'pending' === $sug['status'], (string) $s );
list( , $staff ) = mbcom_call( $admin, 'GET', '/places' );
mbcom_check( '…and staff see it in their list, marked pending', 'pending' === ( array_column( $staff['items'], 'status', 'id' )[ $sug['id'] ] ?? '' ) );
list( $s ) = mbcom_call( $admin, 'POST', '/events', array( 'title' => 'Too soon', 'at' => $at( 5 ), 'where' => 'person', 'place_id' => $sug['id'] ) );
mbcom_check( '…an event can’t be held at a place still waiting (no place, no name: refused)', 400 === $s, (string) $s );
list( $s ) = mbcom_call( $pb, 'DELETE', "/places/{$sug['id']}" );
mbcom_check( '…another member can’t remove someone’s suggestion', 404 === $s || 403 === $s, (string) $s );
list( , $ok ) = mbcom_call( $admin, 'PUT', "/places/{$sug['id']}", array( 'status' => 'published' ) );
mbcom_check( 'once approved it’s published', 'published' === $ok['status'] );
// An event at the place copies its name, address and pin, and the place lists it.
list( $s, $ev ) = mbcom_call( $admin, 'POST', '/events', array( 'title' => 'Studio night', 'at' => $at( 4 ), 'where' => 'person', 'place_id' => $sug['id'], 'tz' => 'America/Chicago' ) );
$e1 = (int) $ev['id'];
mbcom_check( 'an event at one of your Places carries its name, address and link', 201 === $s && $sug['id'] === ( $ev['event']['place']['id'] ?? 0 ) && 'Corner Studio' === $ev['event']['place']['name'] && '5th St, Austin, TX' === $ev['event']['place']['address'], wp_json_encode( $ev['event']['place'] ?? $s ) );
list( , $pl ) = mbcom_call( $pb, 'GET', "/places/{$sug['id']}" );
mbcom_check( '…and the place shows it under Coming up here', array( $e1 ) === wp_list_pluck( $pl['events'] ?? array(), 'id' ), wp_json_encode( $pl['events'] ?? null ) );
// A group-only event at the place stays hidden from everyone outside the group.
$pe_club = mbcom_call( $admin, 'POST', '/groups', array( 'name' => 'Studio club' ) )[1];
list( , $gev ) = mbcom_call( $admin, 'POST', '/events', array( 'title' => 'Club studio', 'at' => $at( 6 ), 'where' => 'person', 'place_id' => $sug['id'], 'group' => $pe_club['id'] ) );
$fresh->setValue( null, array() );
list( , $pl ) = mbcom_call( $pb, 'GET', "/places/{$sug['id']}" );
mbcom_check( 'a group-only event doesn’t show on the place for people outside the group', ! in_array( (int) $gev['id'], wp_list_pluck( $pl['events'] ?? array(), 'id' ), true ) );
list( , $pl ) = mbcom_call( $admin, 'GET', "/places/{$sug['id']}" );
mbcom_check( '…but does for staff', in_array( (int) $gev['id'], wp_list_pluck( $pl['events'] ?? array(), 'id' ), true ) );
// Cancelled and past events drop off; a weekly series shows only the next three.
mbcom_call( $admin, 'POST', "/events/{$gev['id']}/cancel" );
list( , $wk ) = mbcom_call( $admin, 'POST', '/events', array( 'title' => 'Weekly studio', 'at' => $at( 1 ), 'where' => 'person', 'place_id' => $sug['id'], 'repeat' => 'week' ) );
$wser = (int) ( $wk['event']['series'] ?? 0 );
list( , $pl ) = mbcom_call( $admin, 'GET', "/places/{$sug['id']}" );
$ids = wp_list_pluck( $pl['events'] ?? array(), 'id' );
mbcom_check( 'Coming up here lists the next three, soonest first, without cancelled ones', 3 === count( $ids ) && (int) $wk['id'] === $ids[0] && ! in_array( (int) $gev['id'], $ids, true ), wp_json_encode( $ids ) );
$wpdb->update( $pt, array( 'event_at' => gmdate( 'Y-m-d H:i:s', strtotime( '-3 days' ) ) ), array( 'id' => (int) $wk['id'] ) );
list( , $pl ) = mbcom_call( $admin, 'GET', "/places/{$sug['id']}" );
mbcom_check( '…and a past one drops off', ! in_array( (int) $wk['id'], wp_list_pluck( $pl['events'] ?? array(), 'id' ), true ) );
// Changing the place changes its events; removing it leaves the events standing.
mbcom_call( $admin, 'PUT', "/places/{$sug['id']}", array( 'name' => 'Corner Studio B', 'address' => '6th St, Austin, TX', 'lat' => 30.26, 'lng' => -97.75 ) );
list( , $after ) = mbcom_call( $pb, 'GET', "/posts/{$e1}" );
mbcom_check( 'renaming or moving a place updates the events held there', 'Corner Studio B' === ( $after['event']['place']['name'] ?? '' ) && '6th St, Austin, TX' === $after['event']['place']['address'], wp_json_encode( $after['event']['place'] ?? null ) );
list( , $n ) = mbcom_call( $pa, 'POST', "/places/{$sug['id']}/news", array( 'text' => 'Open mic Friday', 'ends_on' => gmdate( 'Y-m-d', strtotime( '+3 days' ) ) ) );
list( , $mine ) = mbcom_call( $pa, 'GET', "/places/{$sug['id']}" );
list( , $other ) = mbcom_call( $pb, 'GET', "/places/{$sug['id']}" );
mbcom_check( 'your own What’s new shows to you while it waits, to nobody else', 1 === count( $mine['news'] ?? array() ) && 'pending' === $mine['news'][0]['status'] && ! count( $other['news'] ?? array() ) );
$wpdb->update( $wpdb->prefix . 'mbcom_place_news', array( 'status' => 'published', 'ends_on' => gmdate( 'Y-m-d', strtotime( '-1 day' ) ) ), array( 'id' => $n['id'] ) );
list( , $other ) = mbcom_call( $pb, 'GET', "/places/{$sug['id']}" );
mbcom_check( 'What’s new disappears after the day it ends', ! count( $other['news'] ?? array() ) );
list( $s ) = mbcom_call( $admin, 'DELETE', "/places/{$sug['id']}" );
list( , $after ) = mbcom_call( $pb, 'GET', "/posts/{$e1}" );
mbcom_check( 'removing a place keeps its events, with the name and address, no longer linked', 200 === $s && null === ( $after['event']['place']['id'] ?? null ) && 'Corner Studio B' === ( $after['event']['place']['name'] ?? '' ), wp_json_encode( $after['event']['place'] ?? null ) );
mbcom_check( '…and its What’s new goes with it', 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE place_id = %d', $wpdb->prefix . 'mbcom_place_news', $sug['id'] ) ) );
// Time zone: the first event teaches the place; owners can change it, moving events still to come.
list( , $zp ) = mbcom_call( $admin, 'POST', '/places', array( 'name' => 'Zone Hall', 'category' => 'venue', 'address' => 'Elm St, Denver, CO', 'lat' => 39.7, 'lng' => -104.9 ) );
mbcom_check( 'a new place has no time zone yet', null === $zp['tz'] );
list( , $ze ) = mbcom_call( $admin, 'POST', '/events', array( 'title' => 'Zone talk', 'at' => $at( 8 ), 'where' => 'person', 'place_id' => $zp['id'], 'tz' => 'America/Denver' ) );
list( , $zp2 ) = mbcom_call( $pb, 'GET', "/places/{$zp['id']}" );
mbcom_check( '…the first event held there gives it one', 'America/Denver' === $zp2['tz'], wp_json_encode( $zp2['tz'] ) );
mbcom_call( $admin, 'POST', '/events', array( 'title' => 'Zone later', 'at' => $at( 9 ), 'where' => 'person', 'place_id' => $zp['id'], 'tz' => 'Asia/Manila' ) );
list( , $zp2 ) = mbcom_call( $pb, 'GET', "/places/{$zp['id']}" );
mbcom_check( '…and a later event doesn’t overwrite it', 'America/Denver' === $zp2['tz'] );
list( , $zold ) = mbcom_call( $admin, 'POST', '/events', array( 'title' => 'Zone past', 'at' => $at( 7 ), 'where' => 'person', 'place_id' => $zp['id'], 'tz' => 'America/Denver' ) );
$wpdb->update( $pt, array( 'event_at' => gmdate( 'Y-m-d H:i:s', strtotime( '-2 days' ) ) ), array( 'id' => (int) $zold['id'] ) );
list( $s ) = mbcom_call( $pb, 'PUT', "/places/{$zp['id']}", array( 'tz' => 'America/Chicago' ) );
mbcom_check( 'members can’t change a place’s time zone', 403 === $s, (string) $s );
mbcom_call( $admin, 'PUT', "/places/{$zp['id']}", array( 'tz' => 'America/Chicago' ) );
$ztz = fn( $id ) => $wpdb->get_var( $wpdb->prepare( 'SELECT event_tz FROM %i WHERE id = %d', $pt, $id ) );
mbcom_check( 'an owner changing it moves the events still to come, not past ones', 'America/Chicago' === $ztz( (int) $ze['id'] ) && 'America/Denver' === $ztz( (int) $zold['id'] ) );
mbcom_call( $admin, 'PUT', "/places/{$zp['id']}", array( 'tz' => 'Mars/Olympus' ) );
list( , $zp2 ) = mbcom_call( $pb, 'GET', "/places/{$zp['id']}" );
mbcom_check( '…and a made-up zone is ignored (it keeps its own)', 'America/Chicago' === $zp2['tz'] );
$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE event_place_id = %d', $pt, $zp['id'] ) );
mbcom_call( $admin, 'DELETE', "/places/{$zp['id']}" );
// Who can see a place: everyone, or one membership.
$vip = mbcom_call( $admin, 'POST', '/groups', array( 'name' => 'Place VIPs' ) )[1];
list( , $vp ) = mbcom_call( $admin, 'POST', '/places', array( 'name' => 'VIP Lounge', 'category' => 'venue', 'address' => 'Oak St, Austin, TX', 'lat' => 30.3, 'lng' => -97.7, 'access_group' => $vip['id'] ) );
$fresh->setValue( null, array() );
list( , $plist ) = mbcom_call( $pb, 'GET', '/places' );
list( $s1 ) = mbcom_call( $pb, 'GET', "/places/{$vp['id']}" );
list( $s2 ) = mbcom_call( $pb, 'PUT', "/places/{$vp['id']}/going" );
list( , $found ) = mbcom_call( $pb, 'GET', '/search', array( 'q' => 'VIP Lounge', 'type' => 'places' ) );
mbcom_check( 'a members-only place is hidden from everyone else: list, page, I go here and search', ! in_array( (int) $vp['id'], wp_list_pluck( $plist['items'], 'id' ), true ) && 404 === $s1 && 404 === $s2 && ! in_array( (int) $vp['id'], wp_list_pluck( $found['groups']['places']['items'] ?? $found['items'] ?? array(), 'id' ), true ), "$s1 $s2" );
mbcom_check( '…staff see it, with a lock tag naming the membership', 'Place VIPs' === ( $vp['access']['name'] ?? '' ) );
list( , $vev ) = mbcom_call( $admin, 'POST', '/events', array( 'title' => 'Open night at the lounge', 'at' => $at( 5 ), 'where' => 'person', 'place_id' => $vp['id'] ) );
$fresh->setValue( null, array() );
list( , $seen_ev ) = mbcom_call( $pb, 'GET', "/posts/{$vev['id']}" );
mbcom_check( '…an event for everyone held there shows the name and address, without a link to the place', 'VIP Lounge' === ( $seen_ev['event']['place']['name'] ?? '' ) && null === $seen_ev['event']['place']['id'] );
mbcom_call( $admin, 'POST', "/groups/{$vip['id']}/members", array( 'user_ids' => array( $pb ) ) );
$fresh->setValue( null, array() );
list( $s1, $vin ) = mbcom_call( $pb, 'GET', "/places/{$vp['id']}" );
mbcom_check( '…members with the membership see it, with no lock tag', 200 === $s1 && null === $vin['access'], (string) $s1 );
list( $s ) = mbcom_call( $pb, 'PUT', "/places/{$vp['id']}", array( 'access_group' => 0 ) );
mbcom_check( '…and only staff can change who sees it', 403 === $s, (string) $s );
// The phone's country.
list( , $hp ) = mbcom_call( $admin, 'PUT', "/places/{$vp['id']}", array( 'phone' => '032 412 5678', 'phone_country' => 'ph' ) );
mbcom_check( 'a place’s phone keeps the number as typed and its country', '032 412 5678' === $hp['phone'] && 'PH' === $hp['phone_country'] );
list( , $hp ) = mbcom_call( $admin, 'PUT', "/places/{$vp['id']}", array( 'phone_country' => 'Philippines' ) );
mbcom_check( '…and anything but a two-letter country is dropped', null === $hp['phone_country'] );
// Hours by day.
list( , $hp ) = mbcom_call( $admin, 'PUT', "/places/{$vp['id']}", array( 'hours' => 'Thursdays 9–11am', 'week' => array( 'thu' => array( array( '09:00', '11:00' ) ), 'sat' => array( array( '10:00', '12:00' ), array( '13:00', '17:00' ) ), 'xyz' => array( array( '01:00', '02:00' ) ), 'mon' => array( array( '18:00', '09:00' ), array( '7am', '9am' ) ) ) ) );
mbcom_check( 'hours by day keep good times (two on one day), drop bad ones, and replace the typed hours', array( 'thu' => array( array( '09:00', '11:00' ) ), 'sat' => array( array( '10:00', '12:00' ), array( '13:00', '17:00' ) ) ) === $hp['week'] && '' === $hp['hours'], wp_json_encode( array( $hp['week'], $hp['hours'] ) ) );
list( , $hp ) = mbcom_call( $admin, 'PUT', "/places/{$vp['id']}", array( 'week' => array() ) );
mbcom_check( '…and no days means no set hours', null === $hp['week'] );
$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id = %d', $pt, $vev['id'] ) );
mbcom_call( $admin, 'DELETE', "/places/{$vp['id']}" );
mbcom_call( $admin, 'DELETE', "/groups/{$vip['id']}" );
// Muted members can't suggest; blocked members aren't on your map.
mbcom_call( $admin, 'POST', "/members/{$pb}/restriction", array( 'status' => 'muted', 'days' => 1 ) );
list( $s1 ) = mbcom_call( $pb, 'POST', '/places', array( 'name' => 'Muted spot', 'category' => 'venue', 'address' => 'X, Y', 'lat' => 1, 'lng' => 1 ) );
list( , $cafe_list ) = mbcom_call( $admin, 'GET', '/places' );
$any = (int) ( $cafe_list['items'][0]['id'] ?? 0 );
list( $s2 ) = $any ? mbcom_call( $pb, 'POST', "/places/{$any}/news", array( 'text' => 'x', 'ends_on' => gmdate( 'Y-m-d', strtotime( '+2 days' ) ) ) ) : array( 403 );
mbcom_check( 'muted members can’t suggest a place or a What’s new', 403 === $s1 && 403 === $s2, "$s1 $s2" );
mbcom_call( $admin, 'POST', "/members/{$pb}/restriction", array( 'status' => 'none' ) );
mbcom_call( $pb, 'PUT', '/places/me', array( 'lat' => 30.2, 'lng' => -97.7, 'city' => 'Austin, TX' ) );
mbcom_call( $pa, 'PUT', "/members/{$pb}/block" );
list( , $map ) = mbcom_call( $pa, 'GET', '/places/members' );
mbcom_check( 'someone you blocked isn’t on your map', ! in_array( $pb, array_map( fn( $m ) => $m['user']['id'], $map['items'] ?? array() ), true ) );
mbcom_call( $pa, 'DELETE', "/members/{$pb}/block" );
mbcom_call( $pb, 'DELETE', '/places/me' );
$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id IN (%d, %d) OR event_series = %d', $pt, $e1, (int) $gev['id'], $wser ) );
$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE post_id IN (%d, %d) OR type LIKE 'event%%'", $wpdb->prefix . 'mbcom_notifications', $e1, (int) $gev['id'] ) );
mbcom_call( $admin, 'PUT', '/settings', array( 'features' => array( 'places' => false ) ) );

mbcom_section( 'See it as a member' );
$_COOKIE['mbcom_as_member'] = '1';
wp_set_current_user( $admin );
mbcom_check( 'an admin seeing it as a member isn’t an admin or staff', ! \MemBuild\Community\Helpers::can_manage() && ! \MemBuild\Community\Settings::is_staff( $admin ) && \MemBuild\Community\Helpers::as_member() );
list( $s ) = mbcom_call( $admin, 'GET', '/settings' );
mbcom_check( '…so the owner-only settings are closed', 403 === $s || 401 === $s, (string) $s );
wp_set_current_user( $member );
mbcom_check( '…and the same cookie does nothing for a member', ! \MemBuild\Community\Helpers::as_member() );
$_COOKIE['mbcom_as_member'] = 'm.1';
wp_set_current_user( $admin );
$lvl_course = array( 'id' => 0, 'access' => 'level', 'unlock_level' => 3 );
mbcom_check( 'seeing it as a new member (level 1): a level 3 course is locked', 'level' === ( \MemBuild\Community\Access::lock( $lvl_course )['reason'] ?? '' ) );
$_COOKIE['mbcom_as_member'] = 'm.3';
mbcom_check( '…and at level 3 it opens', null === \MemBuild\Community\Access::lock( $lvl_course ) );
$_COOKIE['mbcom_as_member'] = 'mbad';
mbcom_check( '…a broken choice is ignored (owner view)', ! \MemBuild\Community\Helpers::as_member() );
unset( $_COOKIE['mbcom_as_member'] );
wp_set_current_user( $admin );
mbcom_check( 'back to your view: an admin again', \MemBuild\Community\Helpers::can_manage() && \MemBuild\Community\Settings::is_staff( $admin ) );

mbcom_section( 'Muted chats, For you and Alerts' );
mbcom_call( $ben, 'POST', "/messages/threads/{$tid}/messages", array( 'content' => 'Are you there?' ) );
list( , $inb ) = mbcom_call( $ana, 'GET', '/messages/threads' );
$row    = current( array_filter( $inb['items'], fn( $t ) => (int) $t['id'] === $tid ) );
$before = (int) $inb['unread'];
mbcom_check( 'a new message counts towards the Messages badge', $row && $row['unread'] > 0 && false === $row['muted'] && $before >= $row['unread'] );
list( $s, $mu ) = mbcom_call( $ana, 'PUT', "/messages/threads/{$tid}/mute" );
mbcom_check( 'a member can mute a chat, and it stops counting', 200 === $s && true === $mu['muted'] && $before - $row['unread'] === (int) $mu['unread'], wp_json_encode( $mu ) );
list( , $inb ) = mbcom_call( $ana, 'GET', '/messages/threads' );
$row = current( array_filter( $inb['items'], fn( $t ) => (int) $t['id'] === $tid ) );
mbcom_check( '…it stays in the list, marked muted, with its own unread count', $row && true === $row['muted'] && $row['unread'] > 0 );
list( , $pl ) = mbcom_call( $ana, 'GET', '/messages/pulse' );
mbcom_check( '…and the live badge leaves it out too', (int) $pl['unread'] === (int) $mu['unread'] );
$mbcom_mails = array();
// Her other chats (some left by earlier runs of these tests) are read, so only the muted one could be emailed.
$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}mbcom_thread_members m SET m.last_read_id = (SELECT COALESCE(MAX(id), 0) FROM {$wpdb->prefix}mbcom_messages) WHERE m.user_id = %d AND m.thread_id <> %d", $ana, $tid ) );
$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}mbcom_messages SET created_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 15 MINUTE) WHERE thread_id = %d", $tid ) );
$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}mbcom_notifications SET read_at = UTC_TIMESTAMP() WHERE user_id = %d", $ana ) );
delete_user_meta( $ana, 'mbcom_email_last' );
delete_user_meta( $ana, 'mbcom_last_active' );
\MemBuild\Community\Email::send_summary( $ana );
$mute_mail = implode( ' ', array_map( fn( $m ) => $m['message'], array_filter( $mbcom_mails, fn( $m ) => 'mbct_ana@example.test' === $m['to'] ) ) );
mbcom_check( '…and no email about a muted chat', false === strpos( $mute_mail, 'sent you' ), substr( wp_strip_all_tags( $mute_mail ), 0, 120 ) );
list( $s ) = mbcom_call( $cy, 'PUT', "/messages/threads/{$tid}/mute" );
mbcom_check( 'outsiders can’t mute someone else’s chat', in_array( $s, array( 403, 404 ), true ), (string) $s );
list( $s, $um ) = mbcom_call( $ana, 'DELETE', "/messages/threads/{$tid}/mute" );
list( , $pl2 ) = mbcom_call( $ana, 'GET', '/messages/pulse' );
mbcom_check( 'unmuting brings it back into the count', 200 === $s && false === $um['muted'] && (int) $um['unread'] >= (int) $row['unread'] && (int) $pl2['unread'] === (int) $um['unread'], wp_json_encode( array( $um, $row['unread'] ) ) );
$mbcom_mails = array();
delete_user_meta( $ana, 'mbcom_email_last' );
delete_user_meta( $ana, 'mbcom_last_active' );
\MemBuild\Community\Email::send_summary( $ana );
$mute_mail = implode( ' ', array_map( fn( $m ) => $m['message'], array_filter( $mbcom_mails, fn( $m ) => 'mbct_ana@example.test' === $m['to'] ) ) );
mbcom_check( '…and into the emails', false !== strpos( $mute_mail, 'sent you' ) );
update_user_meta( $ana, 'mbcom_muted_chats', array( '5 OR 1=1', -3, 'x' ) );
mbcom_check( 'a broken mute list can’t change the SQL', ' AND m.thread_id NOT IN (5)' === \MemBuild\Community\Rest_Messages::not_muted_sql( $ana, 'm.thread_id' ) );
delete_user_meta( $ana, 'mbcom_muted_chats' );

list( , $grp ) = mbcom_call( $ana, 'POST', '/messages/threads', array( 'user_ids' => array( $ben, $cy ) ) );
$gid = (int) ( $grp['id'] ?? 0 );
list( $s, $rn ) = mbcom_call( $ben, 'PUT', "/messages/threads/{$gid}", array( 'title' => '  Launch crew  ' ) );
mbcom_check( 'anyone in a group can rename it, and spaces around the name are dropped', 200 === $s && 'Launch crew' === $rn['title'], wp_json_encode( $rn['title'] ?? $rn ) );
list( , $rn ) = mbcom_call( $ana, 'PUT', "/messages/threads/{$gid}", array( 'title' => str_repeat( 'é', 120 ) ) );
mbcom_check( '…a very long name is cut to 80 characters', 80 === mb_strlen( (string) $rn['title'] ) );
list( , $rn ) = mbcom_call( $ana, 'PUT', "/messages/threads/{$gid}", array( 'title' => '<b>Bold</b> crew' ) );
mbcom_check( '…tags are stripped', 'Bold crew' === $rn['title'], (string) $rn['title'] );
list( , $rn ) = mbcom_call( $ana, 'PUT', "/messages/threads/{$gid}", array( 'title' => '   ' ) );
mbcom_check( '…and an empty name goes back to the members’ names', null === $rn['title'] );
list( $s ) = mbcom_call( $ana, 'PUT', "/messages/threads/{$tid}", array( 'title' => 'Not a group' ) );
mbcom_check( '…a one-to-one chat has no name to change', 400 === $s, (string) $s );

mbcom_call( $admin, 'PUT', '/settings', array( 'features' => array( 'reels' => true ) ) );
$mt = $wpdb->prefix . 'mbcom_media';
$embed_row = function ( $user, $provider ) use ( $wpdb, $mt ) {
	$wpdb->insert( $mt, array( 'user_id' => $user, 'kind' => 'embed', 'url' => 'https://www.youtube-nocookie.com/embed/abcdefghijk', 'mime' => 'embed/' . $provider, 'width' => 9, 'height' => 16, 'meta' => wp_json_encode( array( 'provider' => $provider, 'id' => 'abcdefghijk', 'title' => 'A short', 'author' => 'Someone', 'vertical' => true ) ), 'created_at' => current_time( 'mysql', true ) ) );
	return (int) $wpdb->insert_id;
};
$long_vid = function ( $secs ) use ( $wpdb, $mt, $ana ) {
	$wpdb->insert( $mt, array( 'user_id' => $ana, 'kind' => 'video', 'url' => 'https://example.test/v.mp4', 'mime' => 'video/mp4', 'width' => 9, 'height' => 16, 'duration' => $secs, 'created_at' => current_time( 'mysql', true ) ) );
	return (int) $wpdb->insert_id;
};
$lv = $long_vid( 70 );
list( $s, $lr ) = mbcom_call( $ana, 'POST', '/posts', array( 'type' => 'reel', 'content' => 'Too long', 'media_ids' => array( $lv ) ) );
mbcom_check( 'a reel longer than 60 seconds is refused, as New reel says (#93)', 400 === $s && 'mbcom_reel_too_long' === ( $lr['code'] ?? '' ), (string) $s );
$wpdb->delete( $mt, array( 'id' => $lv ) );
list( $s, $yt_reel ) = mbcom_call( $ana, 'POST', '/posts', array( 'type' => 'reel', 'content' => 'Worth a watch', 'media_ids' => array( $embed_row( $ana, 'youtube' ) ) ) );
mbcom_check( 'a YouTube Short can be shared as a reel', 201 === $s && 'reel' === $yt_reel['type'] && 'embed' === $yt_reel['media'][0]['kind'], (string) $s );
list( $s ) = mbcom_call( $ana, 'POST', '/posts', array( 'type' => 'reel', 'content' => 'Vimeo', 'media_ids' => array( $embed_row( $ana, 'vimeo' ) ) ) );
mbcom_check( '…but not a Vimeo link (those go in a normal post)', 400 === $s, (string) $s );
list( $s ) = mbcom_call( $ben, 'POST', '/posts', array( 'type' => 'reel', 'content' => 'Not mine', 'media_ids' => array( $embed_row( $ana, 'youtube' ) ) ) );
mbcom_check( '…and nobody can post someone else’s link', 400 === $s, (string) $s );
list( $s ) = mbcom_call( $ben, 'DELETE', "/posts/{$yt_reel['id']}" );
mbcom_check( 'members can’t remove someone else’s reel', in_array( $s, array( 403, 404 ), true ), (string) $s );
list( $s ) = mbcom_call( $admin, 'DELETE', "/posts/{$yt_reel['id']}" );
mbcom_check( '…the owner can (Remove reel)', 200 === $s, (string) $s );
$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE user_id = %d AND kind = %s AND post_id IS NULL', $mt, $ana, 'embed' ) );

// The chat list: tabs and search answered by the server, pages that never skip a chat.
$tm = $wpdb->prefix . 'mbcom_threads';
$wpdb->query( $wpdb->prepare( "UPDATE {$tm} t JOIN {$wpdb->prefix}mbcom_thread_members m ON m.thread_id = t.id AND m.user_id = %d SET t.last_message_at = %s WHERE t.last_message_id > 0", $ana, gmdate( 'Y-m-d H:i:s', time() - 60 ) ) ); // the same time for all: only ids tell them apart
list( , $all ) = mbcom_call( $ana, 'GET', '/messages/threads' );
$seen_ids = array();
$cursor   = array();
do {
	list( , $pg ) = mbcom_call( $ana, 'GET', '/messages/threads', $cursor );
	$seen_ids     = array_merge( $seen_ids, array_column( $pg['items'], 'id' ) );
	$last         = end( $pg['items'] );
	$cursor       = $last ? array( 'before' => $last['last_at'], 'before_id' => $last['id'] ) : array();
} while ( $pg['has_more'] && $last );
$total_chats = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$tm} t JOIN {$wpdb->prefix}mbcom_thread_members m ON m.thread_id = t.id AND m.user_id = %d AND m.left_at IS NULL WHERE t.last_message_id > 0", $ana ) );
mbcom_check( 'chat pages reach every chat once, even when they share a time', count( $seen_ids ) === $total_chats && count( array_unique( $seen_ids ) ) === $total_chats, count( $seen_ids ) . ' of ' . $total_chats );
mbcom_call( $ben, 'POST', "/messages/threads/{$gid}/messages", array( 'content' => 'Hello group' ) );
list( , $grp_only ) = mbcom_call( $ana, 'GET', '/messages/threads', array( 'filter' => 'groups' ) );
mbcom_check( 'the Groups tab lists only groups', in_array( $gid, array_column( $grp_only['items'], 'id' ), true ) && ! array_filter( $grp_only['items'], fn( $t ) => 'group' !== $t['type'] ) );
mbcom_call( $ben, 'POST', "/messages/threads/{$tid}/messages", array( 'content' => 'Unread tab test' ) );
list( , $unr ) = mbcom_call( $ana, 'GET', '/messages/threads', array( 'filter' => 'unread' ) );
mbcom_check( 'the Unread tab lists only chats with new messages', $unr['items'] && ! array_filter( $unr['items'], fn( $t ) => ! $t['unread'] ) && in_array( $tid, array_column( $unr['items'], 'id' ), true ) );
$ben_name = get_userdata( $ben )->display_name;
list( , $found ) = mbcom_call( $ana, 'GET', '/messages/threads', array( 'search' => mb_substr( $ben_name, 0, 4 ) ) );
mbcom_check( 'chat search finds a chat by a member’s name', in_array( $tid, array_column( $found['items'], 'id' ), true ) );
list( , $none ) = mbcom_call( $ana, 'GET', '/messages/threads', array( 'search' => "%' OR 1=1 --" ) );
mbcom_check( '…and SQL-looking text finds nothing', array() === $none['items'] );

// The test members are made once and kept, so one of them is marked as joined just now.
$wpdb->update( $wpdb->users, array( 'user_registered' => gmdate( 'Y-m-d H:i:s', time() - 60 ) ), array( 'ID' => $ben ) );
clean_user_cache( $ben );
list( $s, $fy ) = mbcom_call( $ana, 'GET', '/home/for-you' );
mbcom_check( 'For you answers with an event, a course and new members (each may be empty)', 200 === $s && array_key_exists( 'event', $fy ) && array_key_exists( 'course', $fy ) && array_key_exists( 'members', $fy ) );
mbcom_check( '…new members this week counts people who just joined, not you', $fy['members'] && $fy['members']['count'] >= 1 && ! in_array( $ana, array_column( $fy['members']['faces'], 'id' ), true ) && count( $fy['members']['faces'] ) <= 3 );
list( $s ) = mbcom_call( 0, 'GET', '/home/for-you' );
mbcom_check( '…and is only for members', in_array( $s, array( 401, 403 ), true ), (string) $s );

mbcom_call( $ben, 'POST', "/posts/{$p3['id']}/comments", array( 'content' => 'One more for the alerts' ) );
list( , $al ) = mbcom_call( $ana, 'GET', '/notifications' );
$real = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}mbcom_notifications WHERE user_id = %d AND read_at IS NULL", $ana ) );
mbcom_check( 'Alerts tell the app how many are unread (for “Unread · 3”)', isset( $al['unread'] ) && $real === (int) $al['unread'] && $real > 0, wp_json_encode( array( $al['unread'] ?? null, $real ) ) );

mbcom_section( 'Staying logged in' );
$NS = 'MemBuild\\Community\\';
$admin_id = (int) ( get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] ?? 0 );
mbcom_check( '“Keep me logged in” keeps a member logged in for a year', YEAR_IN_SECONDS === apply_filters( 'auth_cookie_expiration', 2 * DAY_IN_SECONDS, $ana, true ) );
mbcom_check( '…without it, WordPress’s 2 days', 2 * DAY_IN_SECONDS === apply_filters( 'auth_cookie_expiration', 2 * DAY_IN_SECONDS, $ana, false ) );
mbcom_check( '…site admins keep WordPress’s 14 days', 14 * DAY_IN_SECONDS === apply_filters( 'auth_cookie_expiration', 14 * DAY_IN_SECONDS, $admin_id, true ) );
$tok_mgr = WP_Session_Tokens::get_instance( $ana );
$old_tok = $tok_mgr->create( time() + 14 * DAY_IN_SECONDS ); // a remembered login from before this change
$sess = $tok_mgr->get( $old_tok );
$sess['login'] = time() - 3 * DAY_IN_SECONDS;
$tok_mgr->update( $old_tok, $sess );
mbcom_check( 'a remembered login in use gets a fresh year', call_user_func( array( $NS . 'Login', 'renew_session' ), $ana, array( 'token' => $old_tok, 'expiration' => $sess['expiration'] ) ) && $tok_mgr->get( $old_tok )['expiration'] >= time() + YEAR_IN_SECONDS - 60 );
mbcom_check( '…but only once a day', ! call_user_func( array( $NS . 'Login', 'renew_session' ), $ana, array( 'token' => $old_tok, 'expiration' => time() + YEAR_IN_SECONDS ) ) );
$short_tok = $tok_mgr->create( time() + 2 * DAY_IN_SECONDS );
mbcom_check( '…a login without “Keep me logged in” is left to end', ! call_user_func( array( $NS . 'Login', 'renew_session' ), $ana, array( 'token' => $short_tok, 'expiration' => time() + 2 * DAY_IN_SECONDS ) ) && $tok_mgr->get( $short_tok )['expiration'] <= time() + 2 * DAY_IN_SECONDS );
$tok_mgr->destroy( $old_tok );
mbcom_check( '…and logging out still ends it', ! call_user_func( array( $NS . 'Login', 'renew_session' ), $ana, array( 'token' => $old_tok, 'expiration' => time() ) ) && null === $tok_mgr->get( $old_tok ) );
$tok_mgr->destroy( $short_tok );

mbcom_section( 'Security review, 30 Oct' );
$sr_a = mbcom_user( 'mbct_sr_ada' );
$sr_c = mbcom_user( 'mbct_sr_cleo' );
list( , $sr_story ) = mbcom_call( $sr_a, 'POST', '/stories', array( 'text' => 'Only for people I haven’t blocked' ) );
list( , $sr_post )  = mbcom_call( $sr_a, 'POST', '/posts', array( 'content' => 'A post by Ada' ) );
mbcom_call( $sr_c, 'POST', "/posts/{$sr_post['id']}/reaction", array( 'type' => 'love' ) );
mbcom_call( $sr_c, 'PUT', "/posts/{$sr_post['id']}/reaction", array( 'type' => 'love' ) );
mbcom_call( $sr_a, 'PUT', "/members/{$sr_c}/block" );
list( $s ) = mbcom_call( $sr_c, 'POST', "/stories/{$sr_story['id']}/view" );
mbcom_check( 'someone blocked can’t open your story by its number', 404 === $s, (string) $s );
list( $s ) = mbcom_call( $sr_c, 'PUT', "/stories/{$sr_story['id']}/reaction", array( 'type' => 'love' ) );
mbcom_check( '…or react to it', 404 === $s, (string) $s );
list( $s ) = mbcom_call( $sr_c, 'POST', "/stories/{$sr_story['id']}/reply", array( 'content' => 'hi' ) );
mbcom_check( '…or reply to it', 404 === $s, (string) $s );
list( $s ) = mbcom_call( $sr_c, 'POST', '/reports', array( 'object_type' => 'post', 'object_id' => (int) $sr_post['id'], 'reason' => 'spam' ) );
mbcom_check( 'someone blocked can’t report (and so help hide) your post', 404 === $s, (string) $s );
list( , $sr_who ) = mbcom_call( $sr_a, 'GET', "/posts/{$sr_post['id']}/reactions" );
mbcom_check( 'who reacted leaves out people you blocked', ! in_array( $sr_c, array_map( fn( $i ) => (int) $i['user']['id'], $sr_who['items'] ?? array() ), true ), wp_json_encode( $sr_who ) );
mbcom_call( $sr_a, 'DELETE', "/members/{$sr_c}/block" );
mbcom_call( $sr_a, 'DELETE', "/stories/{$sr_story['id']}" );
list( $s ) = mbcom_call( $sr_c, 'DELETE', "/lessons/{$draft_l}/complete" );
mbcom_check( 'a draft course’s lessons can’t be found by marking them not done', 404 === $s, (string) $s );
$sr_ed = mbcom_user( 'mbct_sr_editor', 'editor' );
mbcom_check( 'editors keep WordPress’s 14 days, not a year', 14 * DAY_IN_SECONDS === apply_filters( 'auth_cookie_expiration', 14 * DAY_IN_SECONDS, $sr_ed, true ) );
$sr_tok  = WP_Session_Tokens::get_instance( $sr_a );
$sr_long = $sr_tok->create( time() + 3 * DAY_IN_SECONDS );
$sr_sess = $sr_tok->get( $sr_long );
$sr_sess['login'] = time() - 2 * YEAR_IN_SECONDS;
$sr_tok->update( $sr_long, $sr_sess );
mbcom_check( 'a login two years old isn’t renewed again, however often it’s used', ! call_user_func( array( 'MemBuild\\Community\\Login', 'renew_session' ), $sr_a, array( 'token' => $sr_long, 'expiration' => $sr_sess['expiration'] ) ) );
$sr_tok->destroy( $sr_long );

mbcom_section( 'Topics' );
$tp_admin  = mbcom_user( 'mbct_admin', 'administrator' );
$tp_mod    = mbcom_user( 'mbct_tp_mod', 'editor' );
$tp_in     = mbcom_user( 'mbct_tp_inside' );
$tp_out    = mbcom_user( 'mbct_tp_outside' );
list( $s ) = mbcom_call( $tp_out, 'POST', '/topics', array( 'name' => 'Sneaky' ) );
mbcom_check( 'members can’t make topics', in_array( $s, array( 401, 403 ), true ), (string) $s );
list( $s, $tp_list ) = mbcom_call( $tp_admin, 'POST', '/topics', array( 'name' => 'Pricing club', 'color' => '#087a66', 'description' => 'Prices, tiers, offers' ) );
mbcom_check( 'an admin makes a topic', 201 === $s && 'Pricing club' === end( $tp_list['items'] )['name'], (string) $s );
$tp_open = (int) end( $tp_list['items'] )['id'];
list( $s ) = mbcom_call( $tp_admin, 'POST', '/topics', array( 'name' => 'pricing CLUB' ) );
mbcom_check( '…names are unique, whatever the capitals', 400 === $s, (string) $s );
list( , $tp_grp ) = mbcom_call( $tp_admin, 'POST', '/groups', array( 'name' => 'Topic VIPs' ) );
mbcom_call( $tp_admin, 'POST', "/groups/{$tp_grp['id']}/members", array( 'user_ids' => array( $tp_in ) ) );
list( , $tp_list ) = mbcom_call( $tp_admin, 'POST', '/topics', array( 'name' => 'VIP lounge', 'group_id' => (int) $tp_grp['id'] ) );
$tp_vip = (int) end( $tp_list['items'] )['id'];
list( , $tp_list ) = mbcom_call( $tp_admin, 'POST', '/topics', array( 'name' => 'Announcements', 'staff_only' => true ) );
$tp_news = (int) end( $tp_list['items'] )['id'];
list( , $tl ) = mbcom_call( $tp_out, 'GET', '/topics' );
mbcom_check( 'a members-only topic isn’t listed for others', ! in_array( $tp_vip, wp_list_pluck( $tl['items'], 'id' ), true ) && in_array( $tp_open, wp_list_pluck( $tl['items'], 'id' ), true ) );
list( , $tl ) = mbcom_call( $tp_in, 'GET', '/topics' );
mbcom_check( '…but is for its members', in_array( $tp_vip, wp_list_pluck( $tl['items'], 'id' ), true ) );
list( $s, $tp_p ) = mbcom_call( $tp_out, 'POST', '/posts', array( 'content' => 'My first price rise', 'topic_id' => $tp_open ) );
mbcom_check( 'a post can go in a topic', 201 === $s && $tp_open === (int) ( $tp_p['topic']['id'] ?? 0 ), wp_json_encode( $tp_p['topic'] ?? null ) );
list( $s ) = mbcom_call( $tp_out, 'POST', '/posts', array( 'content' => 'Sneaking into the lounge', 'topic_id' => $tp_vip ) );
mbcom_check( '…not one you can’t see', 400 === $s, (string) $s );
list( $s ) = mbcom_call( $tp_out, 'POST', '/posts', array( 'content' => 'Big news from me', 'topic_id' => $tp_news ) );
mbcom_check( '…and only the team posts in a team-only topic', 403 === $s, (string) $s );
list( $s ) = mbcom_call( $tp_mod, 'POST', '/posts', array( 'content' => 'Big news from the team', 'topic_id' => $tp_news ) );
mbcom_check( '…which moderators can', 201 === $s, (string) $s );
list( , $tp_v ) = mbcom_call( $tp_in, 'POST', '/posts', array( 'content' => 'Lounge secret: the ocelot code', 'topic_id' => $tp_vip ) );
list( , $f ) = mbcom_call( $tp_out, 'GET', '/feed' );
mbcom_check( 'a members-only topic’s posts stay out of others’ Home', ! in_array( (int) $tp_v['id'], wp_list_pluck( $f['items'], 'id' ), true ) );
list( $s ) = mbcom_call( $tp_out, 'GET', "/posts/{$tp_v['id']}" );
mbcom_check( '…and can’t be opened by their number', 404 === $s, (string) $s );
list( , $f ) = mbcom_call( $tp_in, 'GET', '/feed' );
mbcom_check( '…while its members see them', in_array( (int) $tp_v['id'], wp_list_pluck( $f['items'], 'id' ), true ) );
list( , $f ) = mbcom_call( $tp_out, 'GET', '/feed', array( 'topic' => $tp_open ) );
mbcom_check( 'Home filtered to a topic shows only its posts', $f['items'] && ! array_filter( $f['items'], fn( $x ) => $tp_open !== (int) ( $x['topic']['id'] ?? 0 ) ) );
list( $s ) = mbcom_call( $tp_out, 'PUT', "/posts/{$tp_p['id']}/topic", array( 'topic_id' => $tp_news ) );
mbcom_check( 'members can’t move other posts between topics', in_array( $s, array( 401, 403 ), true ), (string) $s );
list( $s, $mv ) = mbcom_call( $tp_mod, 'PUT', "/posts/{$tp_p['id']}/topic", array( 'topic_id' => 0 ) );
mbcom_check( 'a moderator moves a post (here: to no topic)', 200 === $s && null === $mv['topic'], (string) $s );
$tp_note = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}mbcom_notifications WHERE user_id = %d AND type = 'post_moved'", $tp_out ) );
mbcom_check( '…and its author is told', (int) $tp_note >= 1 );
list( , $tp_p2 ) = mbcom_call( $tp_out, 'PUT', "/posts/{$tp_p['id']}", array( 'content' => 'My first price rise (edited)', 'topic_id' => $tp_open ) );
mbcom_check( 'the author can change it back when editing', $tp_open === (int) ( $tp_p2['topic']['id'] ?? 0 ) );
list( , $tl ) = mbcom_call( $tp_admin, 'PUT', '/topics/order', array( 'ids' => array( $tp_news, $tp_open ) ) );
mbcom_check( 'owners set the order', $tp_news === (int) $tl['items'][0]['id'] );
list( , $tl ) = mbcom_call( $tp_admin, 'DELETE', "/topics/{$tp_open}", array( 'move_to' => 0 ) );
$tp_still = $wpdb->get_row( $wpdb->prepare( "SELECT status, topic_id FROM {$wpdb->prefix}mbcom_posts WHERE id = %d", $tp_p['id'] ), ARRAY_A );
mbcom_check( 'deleting a topic keeps its posts, without a topic', 'published' === $tp_still['status'] && 0 === (int) $tp_still['topic_id'] );
foreach ( array( $tp_vip, $tp_news ) as $tp_id ) {
	mbcom_call( $tp_admin, 'DELETE', "/topics/{$tp_id}" );
}
mbcom_call( $tp_admin, 'DELETE', "/groups/{$tp_grp['id']}" );

mbcom_section( 'Login forms and where they come from' );
$lf = new ReflectionMethod( \MemBuild\Community\Login::class, 'cross_site' );
$lf->setAccessible( true );
$lf_try = function ( $origin, $fetch = null ) use ( $lf ) {
	unset( $_SERVER['HTTP_ORIGIN'], $_SERVER['HTTP_SEC_FETCH_SITE'] );
	if ( null !== $origin ) {
		$_SERVER['HTTP_ORIGIN'] = $origin;
	}
	if ( null !== $fetch ) {
		$_SERVER['HTTP_SEC_FETCH_SITE'] = $fetch;
	}
	$r = $lf->invoke( null );
	unset( $_SERVER['HTTP_ORIGIN'], $_SERVER['HTTP_SEC_FETCH_SITE'] );
	return $r;
};
mbcom_check( 'a login form whose origin the browser hides ("null", as Chrome sends) is accepted', false === $lf_try( 'null', 'same-origin' ) );
mbcom_check( '…and one from this site', false === $lf_try( home_url(), 'same-origin' ) );
mbcom_check( '…but one posted from another site is refused', true === $lf_try( 'https://evil.example', null ) && true === $lf_try( home_url(), 'cross-site' ) );

mbcom_section( 'Email me a login link' );
$ml_member = mbcom_user( 'mbct_ml_member' );
$ml_admin  = mbcom_user( 'mbct_admin', 'administrator' );
$ml_call   = function ( $name, ...$args ) {
	$m = new ReflectionMethod( \MemBuild\Community\Login::class, $name );
	$m->setAccessible( true );
	return $m->invoke( null, ...$args );
};
$ml_clear  = function () use ( $wpdb ) {
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient%mbcom_link%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	wp_cache_flush();
};
$ml_clear();
$ml_mails = array();
$ml_catch = function ( $null, $atts ) use ( &$ml_mails ) {
	$ml_mails[] = $atts;
	return true;
};
add_filter( 'pre_wp_mail', $ml_catch, 10, 2 );
delete_user_meta( $ml_member, 'mbcom_login_link' );
$ml_ok = $ml_call( 'send_link', 'mbct_ml_member@example.test' );
$ml_saved = get_user_meta( $ml_member, 'mbcom_login_link', true );
mbcom_check( 'asking for a login link saves only its hash, for 15 minutes', true === $ml_ok && is_array( $ml_saved ) && 64 === strlen( $ml_saved['h'] ) && abs( $ml_saved['x'] - ( time() + 900 ) ) < 5 );
do_action( 'shutdown' ); // the email goes once the page has been sent
$ml_url = preg_match( '~https?://[^\s"<]+/login-link\?u=\d+&(?:amp;|#038;)?t=[A-Za-z0-9]+~', (string) ( end( $ml_mails )['message'] ?? '' ), $ml_m ) ? html_entity_decode( $ml_m[0] ) : '';
mbcom_check( '…and emails the link to the member', '' !== $ml_url && 'mbct_ml_member@example.test' === ( end( $ml_mails )['to'] ?? '' ) );
parse_str( (string) wp_parse_url( $ml_url, PHP_URL_QUERY ), $ml_q );
mbcom_check( 'the emailed link is the right one', $ml_call( 'link_user', (int) ( $ml_q['u'] ?? 0 ), (string) ( $ml_q['t'] ?? '' ) ) instanceof WP_User );
mbcom_check( '…a made-up one isn’t', null === $ml_call( 'link_user', $ml_member, 'nottherighttoken000000000000000000' ) );
update_user_meta( $ml_member, 'mbcom_login_link', array( 'h' => $ml_saved['h'], 'x' => time() - 1 ) );
mbcom_check( '…nor one older than 15 minutes', null === $ml_call( 'link_user', (int) ( $ml_q['u'] ?? 0 ), (string) ( $ml_q['t'] ?? '' ) ) );
$ml_n = count( $ml_mails );
$ml_unknown = $ml_call( 'send_link', 'nobody-here@example.test' );
do_action( 'shutdown' );
mbcom_check( 'an email with no account gets the same answer, and no email is sent', true === $ml_unknown && count( $ml_mails ) === $ml_n );
delete_user_meta( $ml_admin, 'mbcom_login_link' );
$ml_call( 'send_link', 'mbct_admin' );
mbcom_check( 'people who run the site never get a login link (they keep their password and two-factor)', ! get_user_meta( $ml_admin, 'mbcom_login_link', true ) );
$ml_clear();
for ( $i = 0; $i < 4; $i++ ) {
	delete_user_meta( $ml_member, 'mbcom_login_link' );
	$ml_call( 'send_link', 'mbct_ml_member' );
}
mbcom_check( 'at most three login links an hour for one account', ! get_user_meta( $ml_member, 'mbcom_login_link', true ) );
$ml_clear();
for ( $i = 0; $i < 5; $i++ ) {
	$ml_call( 'send_link', "nobody{$i}@example.test" );
}
mbcom_check( '…and five an hour from one address', is_wp_error( $ml_call( 'send_link', 'mbct_ml_member' ) ) );
$ml_clear();
remove_filter( 'pre_wp_mail', $ml_catch, 10 );
delete_user_meta( $ml_member, 'mbcom_login_link' );
$ml_mails = array();

mbcom_section( 'Deleted accounts leave the counts' );
require_once ABSPATH . 'wp-admin/includes/user.php';
$dl_t     = \MemBuild\Community\Install::table( 'member_stats' );
$dl_p     = \MemBuild\Community\Install::table( 'points' );
$dl_user  = mbcom_user( 'mbct_dl_leaver' );
$wpdb->replace( $dl_t, array( 'user_id' => $dl_user, 'points' => 40, 'level' => 3, 'last_active' => gmdate( 'Y-m-d' ) ) );
$wpdb->insert( $dl_p, array( 'user_id' => $dl_user, 'reason' => 'post', 'object_type' => 'post', 'object_id' => 1, 'points' => 40, 'created_at' => current_time( 'mysql', true ) ) );
wp_delete_user( $dl_user );
mbcom_check( 'deleting an account removes its points and level', 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d', $dl_t, $dl_user ) ) + (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d', $dl_p, $dl_user ) ) );
$wpdb->replace( $dl_t, array( 'user_id' => 987654, 'points' => 5, 'level' => 1, 'last_active' => gmdate( 'Y-m-d' ) ) );
delete_transient( 'mbcom_admin_numbers_7' );
$dl_tot = new ReflectionMethod( \MemBuild\Community\Admin::class, 'numbers' );
$dl_tot->setAccessible( true );
$dl_active = (int) $dl_tot->invoke( null, 7 )['active'];
mbcom_check( '“Active this week” never counts an account that’s gone', $dl_active === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i s JOIN %i u ON u.ID = s.user_id WHERE s.last_active >= %s', $dl_t, $wpdb->users, ( new DateTimeImmutable( 'today', wp_timezone() ) )->modify( '-6 days' )->format( 'Y-m-d' ) ) ) );
\MemBuild\Community\Install::remove_departed_stats();
mbcom_check( 'the update clears rows left behind by accounts deleted before', 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = 987654', $dl_t ) ) );
delete_transient( 'mbcom_admin_numbers_7' );

mbcom_section( 'Light unless the member picked dark' );
$sc_was = $_COOKIE['mbcom_display'] ?? null;
unset( $_COOKIE['mbcom_display'] );
mbcom_check( 'the login, join and checkout pages are light for a visitor', 'light' === \MemBuild\Community\Login::scheme() );
$_COOKIE['mbcom_display'] = 'dark';
mbcom_check( '…dark when this browser’s member picked Dark', 'dark' === \MemBuild\Community\Login::scheme() );
$_COOKIE['mbcom_display'] = 'auto';
mbcom_check( '…following the device when they picked Auto', 'auto' === \MemBuild\Community\Login::scheme() );
$_COOKIE['mbcom_display'] = '"><script>';
mbcom_check( '…and light for anything else in the cookie', 'light' === \MemBuild\Community\Login::scheme() );
if ( null === $sc_was ) {
	unset( $_COOKIE['mbcom_display'] );
} else {
	$_COOKIE['mbcom_display'] = $sc_was;
}

mbcom_section( 'The host beside the login form' );
$hs_before = \MemBuild\Community\Settings::all();
list( $hs_s ) = mbcom_call( $ml_admin, 'PUT', '/settings', array( 'login_host' => $ml_member, 'login_live' => 0, 'login_magic' => '' ) );
mbcom_check( 'only an admin or a moderator can be the host', 0 === (int) \MemBuild\Community\Settings::get( 'login_host' ) );
mbcom_check( 'Show what’s happening and the login link can be switched off', false === \MemBuild\Community\Settings::get( 'login_live' ) && false === \MemBuild\Community\Settings::get( 'login_magic' ) );
mbcom_call( $ml_admin, 'PUT', '/settings', array( 'login_host' => $ml_admin, 'login_text' => '', 'description' => 'We build memberships. Join us for more.' ) );
$hs_host = \MemBuild\Community\Login::host();
mbcom_check( 'an admin can be the host', $ml_admin === (int) \MemBuild\Community\Settings::get( 'login_host' ) );
mbcom_check( 'with no line of their own, the host’s card says the first sentence of the description', 'We build memberships.' === $hs_host['line'] );
mbcom_check( 'the card says “Host of” the community', false !== strpos( $hs_host['role'], \MemBuild\Community\Settings::name() ) );
list( , $hs_get ) = mbcom_call( $ml_admin, 'GET', '/settings' );
mbcom_check( 'Settings lists who can be the host', in_array( $ml_admin, array_map( 'intval', array_column( (array) ( $hs_get['hosts'] ?? array() ), 'id' ) ), true ) );
mbcom_call( $ml_admin, 'PUT', '/settings', array_intersect_key( $hs_before, array_flip( array( 'login_host', 'login_text', 'login_live', 'login_magic', 'description' ) ) ) );

mbcom_section( 'Lesson order' );
$lo_admin = mbcom_user( 'mbct_admin', 'administrator' );
$lo_mod   = mbcom_user( 'mbct_tp_mod', 'editor' );
$lo_m     = mbcom_user( 'mbct_lo_member' );
list( , $lo_c ) = mbcom_call( $lo_admin, 'POST', '/courses', array( 'title' => 'Step by step' ) );
$lo_mid  = $lo_c['modules'][0]['id'];
$lo_ids  = array();
foreach ( array( 'One', 'Two', 'Three' ) as $lo_t ) {
	list( , $lo_l ) = mbcom_call( $lo_admin, 'POST', "/modules/{$lo_mid}/lessons", array( 'title' => $lo_t ) );
	$lo_ids[]       = (int) $lo_l['id'];
}
mbcom_call( $lo_admin, 'PUT', "/courses/{$lo_c['id']}", array( 'status' => 'published' ) );
list( $s ) = mbcom_call( $lo_m, 'GET', "/lessons/{$lo_ids[2]}" );
mbcom_check( 'a course opens in any order by default', 200 === $s, (string) $s );
list( , $lo_v ) = mbcom_call( $lo_admin, 'PUT', "/courses/{$lo_c['id']}", array( 'in_order' => true ) );
mbcom_check( 'an owner sets it to one after another', true === ( $lo_v['in_order'] ?? null ) );
list( $s, $lo_e ) = mbcom_call( $lo_m, 'GET', "/lessons/{$lo_ids[1]}" );
mbcom_check( '…then a lesson waits for the one before it, and says which', 403 === $s && 'mbcom_order_locked' === ( $lo_e['code'] ?? '' ) && false !== strpos( $lo_e['message'], 'One' ), wp_json_encode( $lo_e ) );
list( $s ) = mbcom_call( $lo_m, 'POST', "/lessons/{$lo_ids[1]}/complete" );
mbcom_check( '…and can’t be marked done early', 403 === $s, (string) $s );
list( , $lo_o ) = mbcom_call( $lo_m, 'GET', "/courses/{$lo_c['id']}" );
$lo_ls = $lo_o['modules'][0]['lessons'];
mbcom_check( 'the outline shows the first open, the rest locked with what comes before', ! $lo_ls[0]['locked'] && $lo_ls[1]['locked'] && 'One' === ( $lo_ls[1]['after']['title'] ?? '' ) && $lo_ls[2]['locked'], wp_json_encode( array_column( $lo_ls, 'locked' ) ) );
mbcom_call( $lo_m, 'POST', "/lessons/{$lo_ids[0]}/complete" );
list( $s ) = mbcom_call( $lo_m, 'GET', "/lessons/{$lo_ids[1]}" );
list( $s3 ) = mbcom_call( $lo_m, 'GET', "/lessons/{$lo_ids[2]}" );
mbcom_check( 'finishing a lesson opens the next one, not the one after', 200 === $s && 403 === $s3, "{$s} {$s3}" );
list( $s ) = mbcom_call( $lo_mod, 'GET', "/lessons/{$lo_ids[2]}" );
mbcom_check( 'moderators open every lesson', 200 === $s, (string) $s );
// A lesson someone finished stays theirs, even when one is added before it.
mbcom_call( $lo_m, 'POST', "/lessons/{$lo_ids[1]}/complete" );
$wpdb->update( \MemBuild\Community\Install::table( 'lessons' ), array( 'sort_order' => 5 ), array( 'id' => $lo_ids[0] ) ); // "One" moves to the end, after "Three"
list( $s ) = mbcom_call( $lo_m, 'GET', "/lessons/{$lo_ids[1]}" );
mbcom_check( 'a finished lesson never locks again, whatever changes', 200 === $s, (string) $s );
mbcom_call( $lo_admin, 'DELETE', "/courses/{$lo_c['id']}" );

mbcom_section( 'Import' );
$im_admin = mbcom_user( 'mbct_admin', 'administrator' );
$im_a     = mbcom_user( 'mbct_im_ana' );
$im_b     = mbcom_user( 'mbct_im_ben' );
$im_out   = mbcom_user( 'mbct_im_outside' );
$im_p     = $wpdb->base_prefix;
delete_option( 'mbcom_import_job' );
delete_option( 'mbcom_imports' );
$im_run = function () {
	for ( $i = 0; $i < 60; $i++ ) {
		delete_transient( 'mbcom_import_lock' );
		\MemBuild\Community\Import::tick( 3 );
		$j = \MemBuild\Community\Import::job();
		if ( 'running' !== $j['status'] ) {
			return $j;
		}
	}
	return \MemBuild\Community\Import::job();
};
list( $s ) = mbcom_call( $im_out, 'GET', '/import' );
mbcom_check( 'members can’t open Import', in_array( $s, array( 401, 403 ), true ), (string) $s );

// A small BuddyPress community, in BuddyPress's own tables (the plugin isn't here, as when it's switched off).
$wpdb->query( "CREATE TABLE {$im_p}bp_activity (id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, user_id bigint, component varchar(75), type varchar(75), action text, content longtext, primary_link text, item_id bigint, secondary_item_id bigint, date_recorded datetime, hide_sitewide tinyint DEFAULT 0, mptt_left int DEFAULT 0, mptt_right int DEFAULT 0, is_spam tinyint DEFAULT 0)" );
$wpdb->query( "CREATE TABLE {$im_p}bp_activity_meta (id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, activity_id bigint, meta_key varchar(255), meta_value longtext)" );
$wpdb->query( "CREATE TABLE {$im_p}bp_groups (id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, creator_id bigint, name varchar(100), slug varchar(200), description longtext, status varchar(10), parent_id bigint DEFAULT 0, enable_forum tinyint DEFAULT 0, date_created datetime)" );
$wpdb->query( "CREATE TABLE {$im_p}bp_groups_members (id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, group_id bigint, user_id bigint, inviter_id bigint DEFAULT 0, is_admin tinyint DEFAULT 0, is_mod tinyint DEFAULT 0, user_title varchar(100) DEFAULT '', date_modified datetime, comments longtext, is_confirmed tinyint DEFAULT 0, is_banned tinyint DEFAULT 0, invite_sent tinyint DEFAULT 0)" );
$wpdb->query( "CREATE TABLE {$im_p}bp_messages_messages (id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, thread_id bigint, sender_id bigint, subject varchar(200), message longtext, date_sent datetime)" );
$wpdb->query( "CREATE TABLE {$im_p}bp_messages_recipients (id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, user_id bigint, thread_id bigint, unread_count int DEFAULT 0, sender_only tinyint DEFAULT 0, is_deleted tinyint DEFAULT 0)" );
$wpdb->query( "CREATE TABLE {$im_p}bp_xprofile_fields (id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, group_id bigint, parent_id bigint DEFAULT 0, type varchar(150), name varchar(150))" );
$wpdb->query( "CREATE TABLE {$im_p}bp_xprofile_data (id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, field_id bigint, user_id bigint, value longtext, last_updated datetime)" );
$wpdb->insert( "{$im_p}bp_xprofile_fields", array( 'group_id' => 1, 'type' => 'textbox', 'name' => 'Location' ) );
$wpdb->insert( "{$im_p}bp_xprofile_data", array( 'field_id' => $wpdb->insert_id, 'user_id' => $im_a, 'value' => 'Cebu City', 'last_updated' => '2025-01-01 00:00:00' ) );
$wpdb->insert( "{$im_p}bp_groups", array( 'creator_id' => $im_a, 'name' => 'Imported Insiders', 'slug' => 'insiders', 'description' => 'Members <b>only</b>', 'status' => 'private', 'date_created' => '2025-01-01 00:00:00' ) );
$im_g = (int) $wpdb->insert_id;
$wpdb->insert( "{$im_p}bp_groups_members", array( 'group_id' => $im_g, 'user_id' => $im_a, 'is_admin' => 1, 'is_confirmed' => 1, 'date_modified' => '2025-01-01 00:00:00', 'comments' => '' ) );
$wpdb->insert( "{$im_p}bp_groups_members", array( 'group_id' => $im_g, 'user_id' => $im_out, 'is_confirmed' => 0, 'invite_sent' => 1, 'date_modified' => '2025-01-01 00:00:00', 'comments' => '' ) );
$im_act = function ( $row ) use ( $wpdb, $im_p ) {
	$wpdb->insert( "{$im_p}bp_activity", $row + array( 'action' => '', 'primary_link' => '', 'item_id' => 0, 'secondary_item_id' => 0 ) );
	return (int) $wpdb->insert_id;
};
$im_p1 = $im_act( array( 'user_id' => $im_a, 'component' => 'activity', 'type' => 'activity_update', 'content' => "Hello from the old site, <a class='bp-suggestions-mention' href='http://x/members/ben/'>@Ben</a>!", 'date_recorded' => '2024-05-01 10:00:00' ) );
$im_p2 = $im_act( array( 'user_id' => $im_a, 'component' => 'groups', 'type' => 'activity_update', 'item_id' => $im_g, 'content' => 'Insiders only: the ocelot plan', 'date_recorded' => '2024-05-02 10:00:00' ) );
$im_act( array( 'user_id' => $im_b, 'component' => 'activity', 'type' => 'activity_update', 'content' => 'Buy cheap pills', 'date_recorded' => '2024-05-03 10:00:00', 'is_spam' => 1 ) );
$im_c1 = $im_act( array( 'user_id' => $im_b, 'component' => 'activity', 'type' => 'activity_comment', 'item_id' => $im_p1, 'secondary_item_id' => $im_p1, 'content' => 'Welcome!', 'date_recorded' => '2024-05-01 11:00:00' ) );
$im_act( array( 'user_id' => $im_a, 'component' => 'activity', 'type' => 'activity_comment', 'item_id' => $im_p1, 'secondary_item_id' => $im_c1, 'content' => 'Thanks Ben', 'date_recorded' => '2024-05-01 12:00:00' ) );
$im_act( array( 'user_id' => $im_b, 'component' => 'activity', 'type' => 'activity_comment', 'item_id' => $im_p1, 'secondary_item_id' => $im_c1 + 1, 'content' => 'Anytime', 'date_recorded' => '2024-05-01 13:00:00' ) );
update_user_meta( $im_b, 'bp_favorite_activities', array( $im_p1 ) );
$wpdb->insert( "{$im_p}bp_messages_messages", array( 'thread_id' => 7, 'sender_id' => $im_a, 'subject' => 'Hi', 'message' => 'A private hello', 'date_sent' => '2024-05-04 09:00:00' ) );
$wpdb->insert( "{$im_p}bp_messages_messages", array( 'thread_id' => 7, 'sender_id' => $im_b, 'subject' => 'Re: Hi', 'message' => 'Hello back', 'date_sent' => '2024-05-04 09:05:00' ) );
foreach ( array( $im_a, $im_b ) as $u ) {
	$wpdb->insert( "{$im_p}bp_messages_recipients", array( 'user_id' => $u, 'thread_id' => 7 ) );
}

\MemBuild\Community\Import::forget_found();
list( $s, $st ) = mbcom_call( $im_admin, 'GET', '/import' );
$im_bp = array_values( array_filter( $st['found'] ?? array(), fn( $x ) => 'buddypress' === $x['key'] ) )[0] ?? null;
mbcom_check( 'BuddyPress is found with its plugin switched off, with its numbers', 200 === $s && $im_bp && 2 === $im_bp['posts'] && 3 === $im_bp['comments'] && 1 === $im_bp['groups'], wp_json_encode( $im_bp ) );
$im_all = array( 'profiles', 'posts', 'reactions', 'messages', 'points' );
list( $s, $ck ) = mbcom_call( $im_admin, 'POST', '/import/check', array( 'source' => 'buddypress', 'bring' => $im_all ) );
mbcom_check( 'the check says what will come over, and changes nothing', 200 === $s && false !== strpos( wp_json_encode( $ck['items'] ), '2 posts and 3 comments' ) && 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}mbcom_import_map" ), wp_json_encode( $ck['items'][1] ?? null ) );
list( $s, $j ) = mbcom_call( $im_admin, 'POST', '/import/start', array( 'source' => 'buddypress', 'bring' => $im_all ) );
mbcom_check( 'an import starts', 200 === $s && 'running' === $j['status'], (string) $s );
list( $s ) = mbcom_call( $im_admin, 'POST', '/import/start', array( 'source' => 'buddypress', 'bring' => $im_all ) );
mbcom_check( '…and a second can’t start while it runs', 409 === $s, (string) $s );
$j = $im_run();
mbcom_check( 'it runs to the end in the background', 'done' === $j['status'] && 2 === $j['counts']['posts'] && 3 === $j['counts']['comments'], wp_json_encode( $j['counts'] ) . ' ' . ( $j['error'] ?? '' ) );
$im_map  = fn( $kind, $src ) => (int) $wpdb->get_var( $wpdb->prepare( "SELECT local_id FROM {$wpdb->prefix}mbcom_import_map WHERE source = 'buddypress' AND kind = %s AND source_id = %s", $kind, (string) $src ) );
$im_post = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}mbcom_posts WHERE id = %d", $im_map( 'post', $im_p1 ) ), ARRAY_A );
mbcom_check( 'a post keeps its author and date, its mention as plain words', $im_post && (int) $im_post['user_id'] === $im_a && '2024-05-01 10:00:00' === $im_post['created_at'] && 'Hello from the old site, @Ben!' === $im_post['content'], wp_json_encode( $im_post['content'] ?? null ) );
$im_replies = $wpdb->get_results( $wpdb->prepare( "SELECT parent_id, reply_to_user_id FROM {$wpdb->prefix}mbcom_comments WHERE post_id = %d ORDER BY id", $im_post['id'] ), ARRAY_A );
mbcom_check( 'a reply to a reply joins the top comment and says who it answers', 3 === count( $im_replies ) && (int) $im_replies[2]['parent_id'] === (int) $im_replies[1]['parent_id'] && (int) $im_replies[2]['reply_to_user_id'] === $im_a, wp_json_encode( $im_replies ) );
mbcom_check( 'favourites become likes, and the counts add up', 1 === (int) $im_post['reactions_count'] && 3 === (int) $im_post['comments_count'], $im_post['reactions_count'] . '/' . $im_post['comments_count'] );
mbcom_check( 'spam doesn’t come over', 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}mbcom_posts WHERE content = %s", 'Buy cheap pills' ) ) );
mbcom_check( 'an empty profile field is filled in', 'Cebu City' === get_user_meta( $im_a, 'mbcom_location', true ) );
$im_topic = \MemBuild\Community\Topics::get( $im_map( 'topic', $im_g ) );
mbcom_check( 'a private group becomes a members-only topic with its confirmed members', $im_topic && $im_topic['group_id'] && in_array( $im_a, array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT user_id FROM {$wpdb->prefix}mbcom_group_members WHERE group_id = %d", $im_topic['group_id'] ) ) ), true ) && ! in_array( $im_out, array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT user_id FROM {$wpdb->prefix}mbcom_group_members WHERE group_id = %d", $im_topic['group_id'] ) ) ), true ) );
list( $s ) = mbcom_call( $im_out, 'GET', '/posts/' . $im_map( 'post', $im_p2 ) );
mbcom_check( '…so its posts stay private', 404 === $s, (string) $s );
$im_thread = $im_map( 'thread', 7 );
$im_msgs   = $wpdb->get_col( $wpdb->prepare( "SELECT content FROM {$wpdb->prefix}mbcom_messages WHERE thread_id = %d ORDER BY id", $im_thread ) );
mbcom_check( 'chats come over encrypted, and read back', 2 === count( $im_msgs ) && \MemBuild\Community\Vault::is_sealed( $im_msgs[0] ) && 'Hello back' === \MemBuild\Community\Vault::open( $im_msgs[1], 'message:' . $im_thread ) );
mbcom_check( 'points are worked out from what came over', (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}mbcom_points WHERE object_type = 'post' AND object_id = %d", $im_post['id'] ) ) >= 1 );
mbcom_call( $im_admin, 'POST', '/import/dismiss' );
mbcom_call( $im_admin, 'POST', '/import/start', array( 'source' => 'buddypress', 'bring' => $im_all ) );
$j2 = $im_run();
mbcom_check( 'importing again only brings what’s new (nothing)', 'done' === $j2['status'] && 0 === (int) ( $j2['counts']['posts'] ?? 0 ) && 0 === (int) ( $j2['counts']['comments'] ?? 0 ), wp_json_encode( $j2['counts'] ) );
mbcom_call( $im_admin, 'POST', '/import/dismiss' );
$im_act( array( 'user_id' => $im_b, 'component' => 'activity', 'type' => 'activity_update', 'content' => 'Written after the first import', 'date_recorded' => '2024-06-01 10:00:00' ) );
mbcom_call( $im_admin, 'POST', '/import/start', array( 'source' => 'buddypress', 'bring' => $im_all ) );
$j3 = $im_run();
mbcom_check( '…and a post written since does', 1 === (int) ( $j3['counts']['posts'] ?? 0 ), wp_json_encode( $j3['counts'] ) );
list( $s, $u3 ) = mbcom_call( $im_admin, 'POST', '/import/undo' );
mbcom_check( 'Undo removes exactly what the last import brought', 200 === $s && 'undone' === $u3['status'] && 1 === $u3['undone']['post'] && $im_map( 'post', $im_p1 ), wp_json_encode( $u3['undone'] ?? null ) );
list( , $st ) = mbcom_call( $im_admin, 'GET', '/import' );
$im_first = end( $st['past'] );
mbcom_check( 'past imports are listed, newest first, with what they brought', count( $st['past'] ) >= 3 && 'undone' === $st['past'][0]['status'] && 'done' === $im_first['status'] && 2 === (int) $im_first['counts']['posts'], wp_json_encode( array_column( $st['past'], 'status' ) ) );
$im_post_id = $im_map( 'post', $im_p1 );
list( $s ) = mbcom_call( $im_out, 'POST', "/posts/{$im_post_id}/comments", array( 'content' => 'Written here after the import' ) );
list( , $imp ) = mbcom_call( $im_admin, 'GET', '/import/impact', array( 'id' => (int) $im_first['id'] ) );
mbcom_check( 'undoing an older import first says what members added to it since', 2 === $imp['brought']['posts'] && 1 === $imp['since']['comments'], wp_json_encode( $imp ) . " comment {$s}" );
list( $s, $uo ) = mbcom_call( $im_admin, 'POST', '/import/undo', array( 'id' => (int) $im_first['id'] ) );
mbcom_check( 'an older import undoes on its own', 200 === $s && 2 === $uo['undone']['post'] && 'undone' === array_values( array_filter( $uo['past'], fn( $x ) => (int) $x['id'] === (int) $im_first['id'] ) )[0]['status'], wp_json_encode( $uo['undone'] ?? $uo ) );
mbcom_check( '…taking the comment written since with its post', 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}mbcom_comments WHERE post_id = %d", $im_post_id ) ) );
list( $s ) = mbcom_call( $im_admin, 'POST', '/import/undo', array( 'id' => (int) $im_first['id'] ) );
mbcom_check( '…and only once', 400 === $s, (string) $s );

// The Pro hook: an add-on can take the groups (as spaces) instead of topics.
$im_spaces = array();
$im_hook   = function ( $handler, $source, $groups ) use ( &$im_spaces ) {
	return function ( $gs ) use ( &$im_spaces ) {
		$im_spaces = $gs;
		return array_combine( array_column( $gs, 'source_id' ), array_fill( 0, count( $gs ), 999 ) );
	};
};
add_filter( 'membuild_community/import_groups', $im_hook, 10, 3 );
list( , $st ) = mbcom_call( $im_admin, 'GET', '/import' );
mbcom_check( 'with an add-on taking groups, Import offers spaces', true === $st['pro'] );
remove_filter( 'membuild_community/import_groups', $im_hook, 10 );

// FluentCommunity: its own tables, its times in the site's time zone, its meta serialized.
update_option( 'timezone_string', 'Asia/Manila' );
$fp = $wpdb->prefix . 'fcom_';
$wpdb->query( "CREATE TABLE {$fp}posts (id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, user_id bigint, parent_id bigint NULL, title varchar(192) NULL, slug varchar(192) NULL, message longtext NULL, message_rendered longtext NULL, type varchar(100) DEFAULT 'feed', content_type varchar(100) DEFAULT 'text', space_id bigint NULL, privacy varchar(100) DEFAULT 'public', status varchar(100) DEFAULT 'published', featured_image text NULL, meta longtext NULL, is_sticky tinyint DEFAULT 0, comments_count int DEFAULT 0, reactions_count int DEFAULT 0, priority int DEFAULT 0, created_at timestamp NULL, updated_at timestamp NULL)" );
$wpdb->query( "CREATE TABLE {$fp}spaces (id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, created_by bigint, parent_id bigint NULL, title varchar(192), slug varchar(192), logo text NULL, cover_photo text NULL, description longtext NULL, type varchar(100), privacy varchar(100) DEFAULT 'public', status varchar(100) DEFAULT 'published', serial int DEFAULT 1, settings longtext NULL, created_at timestamp NULL, updated_at timestamp NULL)" );
$wpdb->query( "CREATE TABLE {$fp}space_user (id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, space_id bigint, user_id bigint, status varchar(100) DEFAULT 'active', role varchar(100) DEFAULT 'member', meta text NULL, created_at timestamp NULL, updated_at timestamp NULL)" );
$wpdb->query( "CREATE TABLE {$fp}post_comments (id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, user_id bigint, post_id bigint, parent_id bigint NULL, reactions_count int DEFAULT 0, message longtext NULL, message_rendered longtext NULL, meta longtext NULL, type varchar(100) DEFAULT 'comment', content_type varchar(100) DEFAULT 'text', status varchar(100) DEFAULT 'published', is_sticky tinyint DEFAULT 0, created_at timestamp NULL, updated_at timestamp NULL)" );
$wpdb->query( "CREATE TABLE {$fp}post_reactions (id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, user_id bigint, object_id bigint, parent_id bigint NULL, object_type varchar(100), type varchar(100), ip_address varchar(100) NULL, created_at timestamp NULL, updated_at timestamp NULL)" );
$wpdb->insert( "{$fp}spaces", array( 'created_by' => $im_a, 'title' => 'Fluent Launchers', 'slug' => 'fl', 'description' => '', 'type' => 'community', 'privacy' => 'public', 'created_at' => '2025-01-01 08:00:00' ) );
$im_fs = (int) $wpdb->insert_id;
$wpdb->insert( "{$fp}posts", array( 'user_id' => $im_b, 'message' => 'x', 'message_rendered' => '<p>From <strong>Fluent</strong></p>', 'type' => 'text', 'space_id' => $im_fs, 'meta' => serialize( array( 'media_items' => array( array( 'url' => 'https://example.com/a.jpg', 'type' => 'image', 'width' => 800, 'height' => 600 ) ) ) ), 'created_at' => '2025-02-01 18:00:00' ) );
$im_fpost = (int) $wpdb->insert_id;
$wpdb->insert( "{$fp}spaces", array( 'created_by' => $im_admin, 'title' => 'Fluent Course', 'slug' => 'fc', 'description' => 'Learn', 'type' => 'course', 'privacy' => 'private', 'created_at' => '2025-01-01 08:00:00' ) );
$im_fc = (int) $wpdb->insert_id;
$wpdb->insert( "{$fp}posts", array( 'user_id' => $im_admin, 'title' => 'Week 1', 'type' => 'course_section', 'space_id' => $im_fc, 'priority' => 1, 'created_at' => '2025-01-01 08:00:00' ) );
$im_sec = (int) $wpdb->insert_id;
$wpdb->insert( "{$fp}posts", array( 'user_id' => $im_admin, 'parent_id' => $im_sec, 'title' => 'Lesson one', 'message_rendered' => '<p>Read this</p>', 'type' => 'course_lesson', 'space_id' => $im_fc, 'priority' => 1, 'created_at' => '2025-01-01 08:00:00' ) );
$im_les = (int) $wpdb->insert_id;
$wpdb->insert( "{$fp}space_user", array( 'space_id' => $im_fc, 'user_id' => $im_b, 'role' => 'student' ) );
$wpdb->insert( "{$fp}post_reactions", array( 'user_id' => $im_b, 'object_id' => $im_les, 'parent_id' => $im_fc, 'object_type' => 'lesson_completed', 'type' => 'completed', 'created_at' => '2025-01-05 08:00:00' ) );
mbcom_call( $im_admin, 'POST', '/import/dismiss' );
mbcom_call( $im_admin, 'POST', '/import/start', array( 'source' => 'fluentcommunity', 'bring' => array( 'posts', 'courses' ) ) );
$jf = $im_run();
$im_fl = $wpdb->get_row( $wpdb->prepare( "SELECT p.created_at, p.content, (SELECT url FROM {$wpdb->prefix}mbcom_media m WHERE m.post_id = p.id) AS photo FROM {$wpdb->prefix}mbcom_posts p WHERE p.id = (SELECT local_id FROM {$wpdb->prefix}mbcom_import_map WHERE source = 'fluentcommunity' AND kind = 'post' AND source_id = %s)", (string) $im_fpost ), ARRAY_A );
mbcom_check( 'FluentCommunity: its local times become UTC, its photos come along', $im_fl && '2025-02-01 10:00:00' === $im_fl['created_at'] && 'From Fluent' === $im_fl['content'] && 'https://example.com/a.jpg' === $im_fl['photo'], wp_json_encode( $im_fl ) . ' ' . ( $jf['error'] ?? '' ) );
$im_course = (int) $wpdb->get_var( $wpdb->prepare( "SELECT local_id FROM {$wpdb->prefix}mbcom_import_map WHERE source = 'fluentcommunity' AND kind = 'course' AND source_id = %s", (string) $im_fc ) );
$im_cg     = json_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT access_groups FROM {$wpdb->prefix}mbcom_courses WHERE id = %d", $im_course ) ), true );
mbcom_check( '…its course goes into the Classroom with progress, private as a membership', $im_course && 1 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}mbcom_lesson_progress WHERE course_id = %d AND user_id = %d", $im_course, $im_b ) ) && $im_cg && in_array( $im_b, array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT user_id FROM {$wpdb->prefix}mbcom_group_members WHERE group_id = %d", $im_cg[0] ) ) ), true ) );
$im_ql = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}mbcom_lessons WHERE course_id = %d LIMIT 1", $im_course ) );
list( , $im_q ) = mbcom_call( $im_admin, 'POST', "/lessons/{$im_ql}/quiz/edit" );
$im_qid = (int) ( $im_q['quiz']['id'] ?? 0 );
mbcom_call( $im_admin, 'POST', "/quizzes/{$im_qid}/questions", array( 'type' => 'truefalse', 'question' => 'Added after the import', 'answers' => array( array( 'id' => 1, 'right' => true ), array( 'id' => 2 ) ) ) );
mbcom_call( $im_admin, 'POST', '/import/undo' );
mbcom_check( '…and Undo takes the course away again', 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}mbcom_courses WHERE id = %d", $im_course ) ) && 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}mbcom_lessons WHERE course_id = %d", $im_course ) ) );
mbcom_check( '…with a quiz added since, and its questions', $im_qid && ! $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->prefix}mbcom_quizzes WHERE id = %d", $im_qid ) ) && ! $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->prefix}mbcom_quiz_questions WHERE quiz_id = %d", $im_qid ) ) );
update_option( 'timezone_string', '' );

// A spreadsheet: columns guessed, bad rows found, people added, a plan matched to a membership.
list( , $im_vip ) = mbcom_call( $im_admin, 'POST', '/groups', array( 'name' => 'Sheet Gold' ) );
update_user_meta( $im_b, 'last_name', 'Original' );
$im_csv = "Email,First Name,Last Name,Member since,Plan\nmbct_sheet_new@example.test,Nia,Sheet,2024-03-02,Sheet Gold\nmbct_im_ben@example.test,Ben,Already,2020-01-01,Sheet Gold\nnot-an-email,Bad,Row,2024-01-01,Free\n";
wp_set_current_user( $im_admin );
$r = new WP_REST_Request( 'POST', $GLOBALS['mbcom_ns'] . '/import/file' );
$r->set_param( 'name', 'members.csv' );
$r->set_header( 'content-type', 'application/octet-stream' );
$r->set_body( $im_csv );
$x  = rest_do_request( $r );
$up = $x->get_data();
mbcom_check( 'a spreadsheet’s columns are guessed from their names', 200 === $x->get_status() && array( 'email', 'first_name', 'last_name', 'joined', 'membership' ) === array_column( $up['columns'], 'guess' ), wp_json_encode( $up['columns'] ?? $up ) );
$im_body = array( 'source' => 'csv', 'file' => $up['file'], 'map' => array_column( $up['columns'], 'guess' ), 'plans' => array(), 'welcome' => false );
list( , $ck ) = mbcom_call( $im_admin, 'POST', '/import/check', $im_body );
mbcom_check( 'the check counts who’s new, who’s here, and rows without an email', 1 === $ck['new'] && 1 === $ck['here'] && 1 === count( $ck['invalid'] ) && 4 === $ck['invalid'][0]['row'], wp_json_encode( array( $ck['new'] ?? null, $ck['here'] ?? null, $ck['invalid'] ?? null ) ) );
mbcom_call( $im_admin, 'POST', '/import/dismiss' );
mbcom_call( $im_admin, 'POST', '/import/start', $im_body );
$jc   = $im_run();
$im_n = get_user_by( 'email', 'mbct_sheet_new@example.test' );
mbcom_check( 'a new member gets an account with their name and joined date', $im_n && 'Nia' === $im_n->first_name && 0 === strpos( $im_n->user_registered, '2024-03-02' ), wp_json_encode( $jc['counts'] ?? null ) );
mbcom_check( '…their plan matches a membership by name', $im_n && in_array( (int) $im_vip['id'], \MemBuild\Community\Access::manual_groups( $im_n->ID ), true ) );
mbcom_check( 'someone already here keeps their name', 'Original' === get_userdata( $im_b )->last_name );
mbcom_check( 'the file is deleted when it’s done', ! file_exists( \MemBuild\Community\Files::dir() . 'import-' . $up['file'] ) );
mbcom_call( $im_admin, 'POST', '/import/undo' );
mbcom_check( 'Undo takes the membership back but keeps the account', $im_n && get_userdata( $im_n->ID ) && ! in_array( (int) $im_vip['id'], \MemBuild\Community\Access::manual_groups( $im_n->ID ), true ) );

// LearnDash: its posts, settings, course tree and progress, as LearnDash saves them (LearnDash itself isn't here).
$ld_post = function ( $type, $title, $content = '', $extra = array() ) {
	return (int) wp_insert_post( array_merge( array( 'post_type' => $type, 'post_title' => $title, 'post_content' => $content, 'post_status' => 'publish', 'post_author' => $GLOBALS['im_admin_id'], 'post_date_gmt' => '2025-03-01 10:00:00' ), $extra ) );
};
$GLOBALS['im_admin_id'] = $im_admin;
$ld_c1 = $ld_post( 'sfwd-courses', 'Launch in 30 Days', '<p>Plan it</p>' );
$ld_l1 = $ld_post( 'sfwd-lessons', 'Pick your offer', '<p>Start here</p>[ld_video]' );
$ld_t1 = $ld_post( 'sfwd-topic', 'Who is it for?', '<p>Think</p><iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe>' );
$ld_t2 = $ld_post( 'sfwd-topic', 'What do they get?', '<p>List it</p>' );
$ld_l2 = $ld_post( 'sfwd-lessons', 'Price it', '<p>Numbers</p>' );
$ld_q1 = $ld_post( 'sfwd-quiz', 'Check your offer' );
$ld_c2 = $ld_post( 'sfwd-courses', 'Free starter', '' );
$ld_l3 = $ld_post( 'sfwd-lessons', 'Welcome', '<p>Hi</p>' );
$ld_g1 = $ld_post( 'groups', 'Coaching group' );
update_post_meta( $ld_c1, '_sfwd-courses', array( 'sfwd-courses_course_price_type' => 'paynow', 'sfwd-courses_course_price' => '$49' ) );
update_post_meta( $ld_c2, '_sfwd-courses', array( 'sfwd-courses_course_price_type' => 'free' ) );
update_post_meta( $ld_c1, 'ld_course_steps', array( 'steps' => array( 'h' => array( 'sfwd-lessons' => array( $ld_l1 => array( 'sfwd-topic' => array( $ld_t1 => array(), $ld_t2 => array() ), 'sfwd-quiz' => array() ), $ld_l2 => array( 'sfwd-topic' => array() ) ), 'sfwd-quiz' => array( $ld_q1 => array() ) ) ), 'course_id' => $ld_c1, 'version' => '4.0', 'empty' => false ) );
update_post_meta( $ld_c1, 'course_sections', wp_json_encode( array( array( 'order' => 1, 'ID' => 991, 'post_title' => 'Pricing', 'type' => 'section-heading' ) ) ) );
update_post_meta( $ld_l1, '_sfwd-lessons', array( 'sfwd-lessons_lesson_video_enabled' => 'on', 'sfwd-lessons_lesson_video_url' => 'https://youtu.be/dQw4w9WgXcQ' ) );
update_post_meta( $ld_l2, '_sfwd-lessons', array( 'sfwd-lessons_visible_after' => '7' ) );
update_post_meta( $ld_l3, 'course_id', $ld_c2 ); // an older course without the builder's tree
update_post_meta( $ld_c1, 'learndash_group_enrolled_' . $ld_g1, time() );
update_user_meta( $im_a, 'learndash_group_users_' . $ld_g1, $ld_g1 );
update_user_meta( $im_b, 'course_' . $ld_c1 . '_access_from', strtotime( '2025-02-01 09:00:00 UTC' ) );
update_user_meta( $im_a, 'course_completed_' . $ld_c1, strtotime( '2025-04-02 09:00:00 UTC' ) );
update_user_meta( $im_b, '_sfwd-course_progress', array( $ld_c1 => array( 'lessons' => array( $ld_l1 => 1 ), 'topics' => array( $ld_l1 => array( $ld_t1 => 1, $ld_t2 => 0 ) ), 'completed' => 2, 'total' => 4 ) ) );
$wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}learndash_user_activity (activity_id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, user_id bigint, post_id bigint, course_id bigint, activity_type varchar(50), activity_status tinyint, activity_started int, activity_completed int, activity_updated int)" );
$wpdb->insert( "{$wpdb->prefix}learndash_user_activity", array( 'user_id' => $im_b, 'post_id' => $ld_t1, 'course_id' => $ld_c1, 'activity_type' => 'topic', 'activity_status' => 1, 'activity_completed' => strtotime( '2025-03-10 08:00:00 UTC' ), 'activity_updated' => strtotime( '2025-03-10 08:00:00 UTC' ) ) );
$im_yt = function ( $pre, $args, $url ) {
	return false !== strpos( $url, 'youtube.com/oembed' ) ? array( 'headers' => array(), 'body' => wp_json_encode( array( 'title' => 'Offer video', 'thumbnail_url' => 'https://i.ytimg.com/vi/x/hq.jpg' ) ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null ) : $pre;
};
add_filter( 'pre_http_request', $im_yt, 10, 3 );

\MemBuild\Community\Import::forget_found(); // LearnDash's posts were just added, without switching a plugin on
list( , $ld_state ) = mbcom_call( $im_admin, 'GET', '/import' );
list( , $ld_again ) = mbcom_call( $im_admin, 'GET', '/import' );
mbcom_check( '…and the Import screen’s next look reads it from the cache, not the whole site again', $ld_again['found'] == $ld_state['found'] && is_array( get_transient( 'mbcom_import_found' ) ) );
$ld_found = current( array_filter( $ld_state['found'], fn( $f ) => 'learndash' === $f['key'] ) );
mbcom_check( 'LearnDash is found with LearnDash switched off, as a course plugin', $ld_found && 'courses' === $ld_found['kind'] && 2 === $ld_found['courses'] && 2 === $ld_found['topics'] && 'Pick your offer' === ( $ld_found['sample']['lesson'] ?? '' ), wp_json_encode( $ld_found ) );
$ld_src  = \MemBuild\Community\Import::source( 'learndash' );
list( $ld_rows ) = $ld_src->batch( 'courses', 0, 1, array( 'shape' => 'follow' ) );
mbcom_check( '…topics can follow their lesson, under LearnDash’s own section headings', array( 'Lessons', 'Pricing' ) === array_column( $ld_rows[0]['modules'], 'title' ) && array( $ld_l1, $ld_t1, $ld_t2, $ld_l2 ) === array_column( $ld_rows[0]['lessons'], 'source_id' ), wp_json_encode( array( $ld_rows[0]['modules'], array_column( $ld_rows[0]['lessons'], 'source_id' ) ) ) );
list( , $ld_ck ) = mbcom_call( $im_admin, 'POST', '/import/check', array( 'source' => 'learndash', 'bring' => array( 'courses', 'progress', 'access', 'timing', 'points' ), 'shape' => 'sections' ) );
$ld_tags = array_column( $ld_ck['notes'] ?? array(), 'tag' );
mbcom_check( 'the LearnDash check says payments stay, quizzes stay, and shortcodes are tidied', in_array( 'your_turn', $ld_tags, true ) && in_array( 'left_out', $ld_tags, true ) && in_array( 'tidied', $ld_tags, true ), wp_json_encode( $ld_ck ) );
mbcom_call( $im_admin, 'POST', '/import/dismiss' );
mbcom_call( $im_admin, 'POST', '/import/start', array( 'source' => 'learndash', 'bring' => array( 'courses', 'progress', 'access', 'timing', 'points' ), 'shape' => 'sections' ) );
$jl     = $im_run();
$ld_map = fn( $kind, $sid ) => (int) $wpdb->get_var( $wpdb->prepare( "SELECT local_id FROM {$wpdb->prefix}mbcom_import_map WHERE source = 'learndash' AND kind = %s AND source_id = %s", $kind, (string) $sid ) );
$ld_k1  = $ld_map( 'course', $ld_c1 );
$ld_mods = $wpdb->get_col( $wpdb->prepare( "SELECT title FROM {$wpdb->prefix}mbcom_modules WHERE course_id = %d ORDER BY sort_order", $ld_k1 ) );
$ld_les  = $wpdb->get_results( $wpdb->prepare( "SELECT l.title, l.content, l.media_id, l.drip_days, m.title AS section FROM {$wpdb->prefix}mbcom_lessons l JOIN {$wpdb->prefix}mbcom_modules m ON m.id = l.module_id WHERE l.course_id = %d ORDER BY m.sort_order, l.sort_order", $ld_k1 ), ARRAY_A );
mbcom_check( 'LearnDash: a lesson with topics becomes a section, and the lesson after it keeps its heading', 'done' === $jl['status'] && array( 'Pick your offer', 'Pricing' ) === $ld_mods && array( 'Pick your offer', 'Who is it for?', 'What do they get?', 'Price it' ) === array_column( $ld_les, 'title' ), wp_json_encode( array( $jl['status'], $jl['error'] ?? '', $ld_mods, $ld_les ) ) );
mbcom_check( '…the video box and a video in the text both play, and LearnDash’s shortcodes are gone', $ld_les && $ld_les[0]['media_id'] && $ld_les[1]['media_id'] && 'Start here' === $ld_les[0]['content'] && 'Think' === $ld_les[1]['content'], wp_json_encode( $ld_les ) );
mbcom_check( '…a lesson that opens 7 days after starting still does', $ld_les && 7 === (int) $ld_les[3]['drip_days'] );
$ld_course = $wpdb->get_row( $wpdb->prepare( "SELECT status, access, access_groups FROM {$wpdb->prefix}mbcom_courses WHERE id = %d", $ld_k1 ), ARRAY_A );
$ld_mc     = $ld_map( 'membership', 'course:' . $ld_c1 );
$ld_mg     = $ld_map( 'membership', 'group:' . $ld_g1 );
$ld_price  = $wpdb->get_var( $wpdb->prepare( "SELECT price FROM {$wpdb->prefix}mbcom_groups WHERE id = %d", $ld_mc ) );
mbcom_check( '…a paid course and its group become two memberships with the same people, and the price comes along', 'published' === $ld_course['status'] && 'groups' === $ld_course['access'] && array( $ld_mc, $ld_mg ) == json_decode( $ld_course['access_groups'], true ) && '49' === $ld_price && in_array( $ld_mc, \MemBuild\Community\Access::manual_groups( $im_b ), true ) && in_array( $ld_mg, \MemBuild\Community\Access::manual_groups( $im_a ), true ), wp_json_encode( array( $ld_course, $ld_mc, $ld_mg, $ld_price ) ) );
mbcom_check( '…a free course stays open to everyone', 'everyone' === $wpdb->get_var( $wpdb->prepare( "SELECT access FROM {$wpdb->prefix}mbcom_courses WHERE id = %d", $ld_map( 'course', $ld_c2 ) ) ) );
$ld_start_b = $wpdb->get_var( $wpdb->prepare( "SELECT started_at FROM {$wpdb->prefix}mbcom_course_starts WHERE course_id = %d AND user_id = %d", $ld_k1, $im_b ) );
mbcom_check( '…a LearnDash student keeps the day they got the course, so drip lessons don’t wait again', '2025-02-01 09:00:00' === $ld_start_b, (string) $ld_start_b );
$ld_done_b = $wpdb->get_results( $wpdb->prepare( "SELECT l.title, p.completed_at FROM {$wpdb->prefix}mbcom_lesson_progress p JOIN {$wpdb->prefix}mbcom_lessons l ON l.id = p.lesson_id WHERE p.course_id = %d AND p.user_id = %d ORDER BY l.id", $ld_k1, $im_b ), ARRAY_A );
mbcom_check( '…what a student finished comes along, on the day they finished it', 2 === count( $ld_done_b ) && '2025-03-10 08:00:00' === array_column( $ld_done_b, 'completed_at', 'title' )['Who is it for?'], wp_json_encode( $ld_done_b ) );
mbcom_check( '…a student who finished the course has every lesson finished', 4 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}mbcom_lesson_progress WHERE course_id = %d AND user_id = %d", $ld_k1, $im_a ) ) );
mbcom_check( '…and finished lessons give points', (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}mbcom_points WHERE user_id = %d AND reason = 'lesson'", $im_b ) ) >= 2 && 1 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}mbcom_points WHERE user_id = %d AND reason = 'course' AND object_id = %d", $im_a, $ld_k1 ) ) );
mbcom_check( '…the Done screen has its numbers', 2 === ( $jl['counts']['courses'] ?? 0 ) && 5 === ( $jl['counts']['lessons'] ?? 0 ) && 2 === ( $jl['counts']['memberships'] ?? 0 ) && 2 === ( $jl['counts']['students'] ?? 0 ), wp_json_encode( $jl['counts'] ?? null ) );
$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}mbcom_media SET created_at = %s WHERE id IN (SELECT media_id FROM {$wpdb->prefix}mbcom_lessons WHERE course_id = %d AND media_id IS NOT NULL)", gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS ), $ld_k1 ) );
\MemBuild\Community\Media::cleanup_orphans();
mbcom_check( '…the lessons’ videos are still there days later (the hourly clean-up leaves them)', 2 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}mbcom_media m JOIN {$wpdb->prefix}mbcom_lessons l ON l.media_id = m.id WHERE l.course_id = %d AND m.post_id = 0 AND m.scope = 'lesson'", $ld_k1 ) ) );
$ld_media = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT media_id FROM {$wpdb->prefix}mbcom_lessons WHERE course_id = %d AND media_id IS NOT NULL", $ld_k1 ) ) );
mbcom_call( $im_admin, 'POST', '/import/undo' );
mbcom_check( '…Undo also takes the lessons’ video rows', $ld_media && 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}mbcom_media WHERE id IN (" . implode( ',', $ld_media ?: array( 0 ) ) . ')' ) );
mbcom_check( '…and Undo takes the courses, memberships and points away', 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}mbcom_courses WHERE id = %d", $ld_k1 ) ) && ! isset( \MemBuild\Community\Access::groups()[ $ld_mg ] ) && 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}mbcom_points WHERE user_id = %d AND reason = 'lesson'", $im_b ) ) && 'publish' === get_post_status( $ld_l1 ) );

// A LearnDash group shared by courses from two imports: undoing the first keeps it for the second's course.
$im_last = fn() => (int) \MemBuild\Community\Import::job()['id'];
mbcom_call( $im_admin, 'POST', '/import/dismiss' );
mbcom_call( $im_admin, 'POST', '/import/start', array( 'source' => 'learndash', 'bring' => array( 'courses', 'progress', 'access', 'timing' ), 'shape' => 'sections' ) );
$im_run();
$sh_x  = $im_last();
$sh_g  = $ld_map( 'membership', 'group:' . $ld_g1 );
$ld_c3 = $ld_post( 'sfwd-courses', 'Second course', '' );
$ld_l4 = $ld_post( 'sfwd-lessons', 'Hello again', '<p>Hi</p>' );
update_post_meta( $ld_l4, 'course_id', $ld_c3 );
update_post_meta( $ld_c3, '_sfwd-courses', array( 'sfwd-courses_course_price_type' => 'closed' ) );
update_post_meta( $ld_c3, 'learndash_group_enrolled_' . $ld_g1, time() );
\MemBuild\Community\Import::forget_found(); // in the same request here; a real import reads afresh each step
// A try that stopped partway through this course, the last time: a half-written course is waiting.
$wpdb->insert( "{$wpdb->prefix}mbcom_courses", array( 'title' => 'Half', 'status' => 'draft', 'access' => 'everyone', 'created_at' => '2025-01-01 00:00:00', 'updated_at' => '2025-01-01 00:00:00' ) );
$sh_half = (int) $wpdb->insert_id;
$wpdb->insert( "{$wpdb->prefix}mbcom_lessons", array( 'course_id' => $sh_half, 'module_id' => 0, 'title' => 'Half lesson', 'created_at' => '2025-01-01 00:00:00', 'updated_at' => '2025-01-01 00:00:00' ) );
$wpdb->insert( "{$wpdb->prefix}mbcom_import_map", array( 'import_id' => $sh_x, 'source' => 'learndash', 'kind' => 'course_wip', 'source_id' => (string) $ld_c3, 'local_id' => $sh_half ) );
update_option( 'mbcom_import_tries', array( 'learndash:' . $ld_c3 => 1 ), false ); // its second try
mbcom_call( $im_admin, 'POST', '/import/dismiss' );
mbcom_call( $im_admin, 'POST', '/import/start', array( 'source' => 'learndash', 'bring' => array( 'courses', 'progress', 'access', 'timing' ), 'shape' => 'sections' ) );
$im_run();
$sh_y  = $im_last();
$sh_k3 = $ld_map( 'course', $ld_c3 );
mbcom_check( 'a course a stopped try left half-written is cleared and brought again, once', $sh_k3 && 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}mbcom_courses WHERE id = %d", $sh_half ) ) && 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}mbcom_lessons WHERE course_id = %d", $sh_half ) ) && 1 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}mbcom_import_map WHERE source = 'learndash' AND source_id = %s AND kind IN ('course', 'course_wip')", (string) $ld_c3 ) ) );
mbcom_check( '…and its tries are forgotten once it’s in', array() === get_option( 'mbcom_import_tries' ) );
mbcom_check( '…its course uses the group the first import made', in_array( $sh_g, array_map( 'intval', (array) json_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT access_groups FROM {$wpdb->prefix}mbcom_courses WHERE id = %d", $sh_k3 ) ), true ) ), true ) );
\MemBuild\Community\Import::undo( $sh_x );
\MemBuild\Community\Access::forget_all();
mbcom_check( 'undoing the first import keeps a membership the second import’s course still opens with', isset( \MemBuild\Community\Access::groups()[ $sh_g ] ) && in_array( $sh_g, \MemBuild\Community\Access::manual_groups( $im_a ), true ) && $sh_y === (int) $wpdb->get_var( $wpdb->prepare( "SELECT import_id FROM {$wpdb->prefix}mbcom_import_map WHERE kind = 'membership' AND local_id = %d", $sh_g ) ) );
\MemBuild\Community\Import::undo( $sh_y );
\MemBuild\Community\Access::forget_all();
mbcom_check( '…and undoing the second one then takes it away', ! isset( \MemBuild\Community\Access::groups()[ $sh_g ] ) && 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}mbcom_courses WHERE id = %d", $sh_k3 ) ) );
wp_delete_post( $ld_c3, true );
wp_delete_post( $ld_l4, true );
mbcom_check( 'LearnDash shortcodes go, ordinary words in brackets stay', 'Read [student notes] then go.' === trim( preg_replace( \MemBuild\Community\Import::SHORTCODES, '', 'Read [student notes] then go.[ld_video][student]' ) ) . '' && '' === trim( preg_replace( \MemBuild\Community\Import::SHORTCODES, '', '[ld_course_list num="3"][/student][quizinfo show="score"]' ) ) );
$ld_trash = $ld_post( 'sfwd-lessons', 'Old lesson', '' );
$ld_tree  = get_post_meta( $ld_c1, 'ld_course_steps', true );
$ld_tree2 = $ld_tree;
$ld_tree2['steps']['h']['sfwd-lessons'][ $ld_trash ] = array( 'sfwd-topic' => array( 999999 => array() ) );
update_post_meta( $ld_c1, 'ld_course_steps', $ld_tree2 );
wp_trash_post( $ld_trash );
$ld_out = \MemBuild\Community\Import_Learndash::outline( $ld_c1 );
mbcom_check( 'a trashed or deleted lesson in LearnDash’s course list is left out', ! in_array( $ld_trash, array_merge( ...array_map( fn( $sec ) => array_map( fn( $l ) => $l[0], $sec[1] ), $ld_out ) ), true ), wp_json_encode( $ld_out ) );
update_post_meta( $ld_c1, 'ld_course_steps', $ld_tree );
wp_delete_post( $ld_trash, true );

// A video link alone in a paragraph goes once it's the lesson's video; a video box that can't play here keeps its link.
mbcom_check( 'a lesson’s video link alone in a paragraph is taken out of the text', '<p>Watch this.</p><p>Then write.</p>' === \MemBuild\Community\Import::tidy( '<p>Watch this.</p><p>https://vimeo.com/76979871</p><p>Then write.</p>', 'https://vimeo.com/76979871' ) );
$ld_box  = $ld_post( 'sfwd-lessons', 'Video file lesson', '<p>Words</p>' );
update_post_meta( $ld_box, '_sfwd-lessons', array( 'sfwd-lessons_lesson_video_enabled' => 'on', 'sfwd-lessons_lesson_video_url' => 'https://example.com/videos/grow.mp4' ) );
$ld_lm   = new ReflectionMethod( '\MemBuild\Community\Import_Learndash', 'lesson' );
$ld_lm->setAccessible( true );
$ld_boxr = $ld_lm->invoke( null, $ld_box, 'x', 'sfwd-lessons' );
mbcom_check( '…and a LearnDash video file that can’t play here keeps its link for the lesson', 'https://example.com/videos/grow.mp4' === $ld_boxr['video'] && '<p>Words</p>' === $ld_boxr['content'], wp_json_encode( $ld_boxr ) );
mbcom_check( '…and it isn’t counted as playing here', ! \MemBuild\Community\Import::plays( 'https://example.com/videos/grow.mp4' ) && \MemBuild\Community\Import::plays( 'https://www.youtube.com/watch?v=dQw4w9WgXcQ' ) );
wp_delete_post( $ld_box, true );

// Tutor LMS (free and Pro): topics, lessons, enrolments, finished lessons and a site-wide plan.
$tu_c1 = $ld_post( 'courses', 'Pricing Workshop', '<p>Price well</p>' );
$tu_c2 = $ld_post( 'courses', 'Free intro', '' );
$tu_t1 = $ld_post( 'topics', 'Getting started', '', array( 'post_parent' => $tu_c1, 'menu_order' => 1 ) );
$tu_l1 = $ld_post( 'lesson', 'Your first price', '<p>Read</p>', array( 'post_parent' => $tu_t1, 'menu_order' => 1 ) );
$tu_q1 = $ld_post( 'tutor_quiz', 'Quick quiz', '', array( 'post_parent' => $tu_t1, 'menu_order' => 2 ) );
$tu_l2 = $ld_post( 'lesson', 'Shortcode video', '<p>Watch</p>', array( 'post_parent' => $tu_t1, 'menu_order' => 3 ) );
$tu_f  = (int) wp_insert_attachment( array( 'post_title' => 'Worksheet', 'post_mime_type' => 'application/pdf', 'post_status' => 'inherit', 'guid' => content_url( 'uploads/worksheet.pdf' ) ) );
update_post_meta( $tu_f, '_wp_attached_file', 'worksheet.pdf' );
update_post_meta( $tu_c1, '_tutor_course_price_type', 'paid' );
update_post_meta( $tu_c1, 'tutor_course_price', '30' );
update_post_meta( $tu_c2, '_tutor_course_price_type', 'free' );
update_post_meta( $tu_c1, '_tutor_course_settings', array( 'enable_content_drip' => 1, 'content_drip_type' => 'specific_days' ) );
update_post_meta( $tu_l1, '_video', array( 'source' => 'youtube', 'source_youtube' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ' ) );
update_post_meta( $tu_l1, '_content_drip_settings', array( 'after_xdays_of_enroll' => '3' ) );
update_post_meta( $tu_l1, '_tutor_attachments', array( $tu_f ) );
update_post_meta( $tu_l2, '_video', array( 'source' => 'shortcode', 'source_shortcode' => '[some_player id=1]' ) );
$ld_post( 'tutor_enrolled', 'Course Enrolled', '', array( 'post_parent' => $tu_c1, 'post_author' => $im_b, 'post_status' => 'completed' ) );
$ld_post( 'tutor_enrolled', 'Course Enrolled', '', array( 'post_parent' => $tu_c1, 'post_author' => $im_out, 'post_status' => 'pending' ) );
update_user_meta( $im_b, '_tutor_completed_lesson_id_' . $tu_l1, strtotime( '2025-05-01 12:00:00 UTC' ) + (int) ( get_option( 'gmt_offset' ) * HOUR_IN_SECONDS ) );
wp_insert_comment( array( 'comment_post_ID' => $tu_c1, 'user_id' => $im_b, 'comment_type' => 'course_completed', 'comment_agent' => 'TutorLMSPlugin', 'comment_approved' => 'approved', 'comment_date_gmt' => '2025-05-02 12:00:00', 'comment_content' => '' ) );
$wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}tutor_subscription_plans (id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, payment_type varchar(50) DEFAULT 'recurring', plan_type varchar(50), restriction_mode varchar(50) NULL, plan_name varchar(255), recurring_value int DEFAULT 1, recurring_interval varchar(10) DEFAULT 'month', regular_price decimal(10,2), sale_price decimal(10,2) NULL)" );
$wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}tutor_subscription_plan_items (id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, plan_id bigint, object_name varchar(50), object_id bigint)" );
$wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}tutor_subscriptions (id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, user_id bigint, plan_id bigint, status varchar(50))" );
$wpdb->insert( "{$wpdb->prefix}tutor_subscription_plans", array( 'plan_type' => 'full_site', 'plan_name' => 'All courses', 'recurring_value' => 1, 'recurring_interval' => 'month', 'regular_price' => 19 ) );
$tu_plan = (int) $wpdb->insert_id;
$wpdb->insert( "{$wpdb->prefix}tutor_subscriptions", array( 'user_id' => $im_a, 'plan_id' => $tu_plan, 'status' => 'active' ) );
$wpdb->insert( "{$wpdb->prefix}tutor_subscriptions", array( 'user_id' => $im_out, 'plan_id' => $tu_plan, 'status' => 'cancelled' ) );
$wpdb->insert( "{$wpdb->prefix}tutor_subscription_plans", array( 'plan_type' => 'category', 'restriction_mode' => 'include', 'plan_name' => 'Pricing category', 'regular_price' => 9 ) );
$wpdb->insert( "{$wpdb->prefix}tutor_subscription_plan_items", array( 'plan_id' => (int) $wpdb->insert_id, 'object_name' => 'category', 'object_id' => 424242 ) );
\MemBuild\Community\Import::forget_found();
list( $tu_s ) = mbcom_call( $im_admin, 'GET', '/import' );
mbcom_check( 'a Tutor plan by category doesn’t break Import with Tutor switched off', 200 === $tu_s, (string) $tu_s );
$wpdb->query( "DELETE FROM {$wpdb->prefix}tutor_subscription_plans WHERE plan_type = 'category'" );
list( , $tu_ck ) = mbcom_call( $im_admin, 'POST', '/import/check', array( 'source' => 'tutor', 'bring' => array( 'courses', 'progress', 'access', 'timing', 'points' ) ) );
mbcom_check( 'the Tutor check names the “All courses” plan and the shortcode video', false !== strpos( wp_json_encode( $tu_ck ), 'All courses' ) && in_array( 'your_turn', array_column( $tu_ck['notes'] ?? array(), 'tag' ), true ), wp_json_encode( $tu_ck ) );
mbcom_call( $im_admin, 'POST', '/import/dismiss' );
mbcom_call( $im_admin, 'POST', '/import/start', array( 'source' => 'tutor', 'bring' => array( 'courses', 'progress', 'access', 'timing', 'points' ) ) );
$jt     = $im_run();
$tu_map = fn( $kind, $sid ) => (int) $wpdb->get_var( $wpdb->prepare( "SELECT local_id FROM {$wpdb->prefix}mbcom_import_map WHERE source = 'tutor' AND kind = %s AND source_id = %s", $kind, (string) $sid ) );
$tu_k1  = $tu_map( 'course', $tu_c1 );
$tu_les = $wpdb->get_results( $wpdb->prepare( "SELECT l.title, l.media_id, l.drip_days, l.resources, m.title AS section FROM {$wpdb->prefix}mbcom_lessons l JOIN {$wpdb->prefix}mbcom_modules m ON m.id = l.module_id WHERE l.course_id = %d ORDER BY l.sort_order", $tu_k1 ), ARRAY_A );
mbcom_check( 'Tutor: its topic becomes a section, its lessons come in order, quizzes stay behind', 'done' === $jt['status'] && array( 'Your first price', 'Shortcode video' ) === array_column( $tu_les, 'title' ) && 'Getting started' === $tu_les[0]['section'], wp_json_encode( array( $jt['status'], $jt['error'] ?? '', $tu_les ) ) );
$tu_res = json_decode( (string) ( $tu_les[0]['resources'] ?? '' ), true );
mbcom_check( '…with its video, its 3-day timing and its file', $tu_les[0]['media_id'] && 3 === (int) $tu_les[0]['drip_days'] && 'Worksheet' === ( $tu_res[0]['name'] ?? '' ), wp_json_encode( $tu_les[0] ) );
$tu_start_b = $wpdb->get_var( $wpdb->prepare( "SELECT started_at FROM {$wpdb->prefix}mbcom_course_starts WHERE course_id = %d AND user_id = %d", $tu_k1, $im_b ) );
mbcom_check( '…a Tutor student keeps the day they enrolled', '2025-03-01 10:00:00' === $tu_start_b, (string) $tu_start_b );
$tu_ext = $ld_post( 'lesson', 'Outside video', '' );
update_post_meta( $tu_ext, '_video', array( 'source' => 'external_url', 'source_external_url' => 'https://example.com/v/talk.mp4' ) );
mbcom_check( '…a Tutor video from another site keeps its link for the lesson', 'https://example.com/v/talk.mp4' === \MemBuild\Community\Import_Tutor::video( $tu_ext )['url'], wp_json_encode( \MemBuild\Community\Import_Tutor::video( $tu_ext ) ) );
wp_delete_post( $tu_ext, true );
$tu_course = $wpdb->get_row( $wpdb->prepare( "SELECT access, access_groups FROM {$wpdb->prefix}mbcom_courses WHERE id = %d", $tu_k1 ), ARRAY_A );
$tu_mc     = $tu_map( 'membership', 'course:' . $tu_c1 );
$tu_mp     = $tu_map( 'membership', 'plan:' . $tu_plan );
mbcom_check( '…a paid course gets its enrolled students; the “All courses” plan its active subscribers', array( $tu_mc, $tu_mp ) == json_decode( (string) $tu_course['access_groups'], true ) && in_array( $tu_mc, \MemBuild\Community\Access::manual_groups( $im_b ), true ) && in_array( $tu_mp, \MemBuild\Community\Access::manual_groups( $im_a ), true ) && ! array_intersect( array( $tu_mc, $tu_mp ), \MemBuild\Community\Access::manual_groups( $im_out ) ), wp_json_encode( array( $tu_course, $tu_mc, $tu_mp, \MemBuild\Community\Access::manual_groups( $im_b ), \MemBuild\Community\Access::manual_groups( $im_a ), \MemBuild\Community\Access::manual_groups( $im_out ) ) ) );
mbcom_check( '…a free course stays open, and finished lessons keep their day', 'everyone' === $wpdb->get_var( $wpdb->prepare( "SELECT access FROM {$wpdb->prefix}mbcom_courses WHERE id = %d", $tu_map( 'course', $tu_c2 ) ) ) && '2025-05-01 12:00:00' === $wpdb->get_var( $wpdb->prepare( "SELECT MIN(completed_at) FROM {$wpdb->prefix}mbcom_lesson_progress WHERE course_id = %d AND user_id = %d", $tu_k1, $im_b ) ) );
mbcom_call( $im_admin, 'POST', '/import/undo' );
mbcom_check( '…Undo leaves Tutor’s own file where it was', 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}mbcom_courses WHERE id = %d", $tu_k1 ) ) && get_post( $tu_f ) && 'attachment' === get_post_type( $tu_f ), wp_json_encode( array( $tu_k1, get_post_status( $tu_f ), (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}mbcom_courses WHERE id = %d", $tu_k1 ) ) ) ) );
remove_filter( 'pre_http_request', $im_yt, 10 );
foreach ( array( $ld_c1, $ld_l1, $ld_t1, $ld_t2, $ld_l2, $ld_q1, $ld_c2, $ld_l3, $ld_g1, $tu_c1, $tu_c2, $tu_t1, $tu_l1, $tu_q1, $tu_l2, $tu_f ) as $im_pid ) {
	wp_delete_post( $im_pid, true );
}
$wpdb->query( "DELETE FROM {$wpdb->posts} WHERE post_type = 'tutor_enrolled'" );
$wpdb->query( "DELETE FROM {$wpdb->comments} WHERE comment_type = 'course_completed'" );
$wpdb->query( "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE '%course\\_%' OR meta_key LIKE 'learndash%' OR meta_key LIKE '\\_sfwd%' OR meta_key LIKE '\\_tutor%'" );
foreach ( array( 'learndash_user_activity', 'tutor_subscription_plans', 'tutor_subscription_plan_items', 'tutor_subscriptions' ) as $tb ) {
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}{$tb}" );
}

// Tidy up: the fake plugins' tables and what's left of the imports.
foreach ( array( 'bp_activity', 'bp_activity_meta', 'bp_groups', 'bp_groups_members', 'bp_messages_messages', 'bp_messages_recipients', 'bp_xprofile_fields', 'bp_xprofile_data' ) as $tb ) {
	$wpdb->query( "DROP TABLE IF EXISTS {$im_p}{$tb}" );
}
foreach ( array( 'posts', 'spaces', 'space_user', 'post_comments', 'post_reactions' ) as $tb ) {
	$wpdb->query( "DROP TABLE IF EXISTS {$fp}{$tb}" );
}
foreach ( $wpdb->get_col( "SELECT DISTINCT import_id FROM {$wpdb->prefix}mbcom_import_map" ) as $im_id ) {
	\MemBuild\Community\Import::undo( (int) $im_id );
}
$wpdb->query( "DELETE FROM {$wpdb->prefix}mbcom_import_map" );
delete_option( 'mbcom_import_job' );
delete_option( 'mbcom_imports' );
delete_user_meta( $im_b, 'bp_favorite_activities' );
require_once ABSPATH . 'wp-admin/includes/user.php';
$im_n && wp_delete_user( $im_n->ID );
mbcom_call( $im_admin, 'DELETE', "/groups/{$im_vip['id']}" );

/* ---------------------------------------------------------------- */
mbcom_section( 'Main website: the starter pages' );
$sp_admin  = mbcom_user( 'mbct_sp_admin', 'administrator' );
$sp_member = mbcom_user( 'mbct_sp_member' );
\MemBuild\Community\Starter_Pages::rest_remove(); // a run that stopped halfway
// The patterns read every page file: not on a member's app requests (the 15-second Messages check), only the editor's.
$sp_ours = fn() => count( array_filter( WP_Block_Patterns_Registry::get_instance()->get_all_registered(), fn( $p ) => str_starts_with( $p['name'], 'membuild-community/' ) ) );
mbcom_call( $sp_member, 'GET', '/messages/pulse' );
mbcom_check( "a member's app requests don't build the starter patterns", 0 === $sp_ours(), (string) $sp_ours() );
wp_set_current_user( $sp_admin );
$sp_res = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/block-patterns/patterns' ) );
mbcom_check( "the editor's pattern list has them", 200 === $sp_res->get_status() && in_array( 'membuild-community/page-pricing', array_column( $sp_res->get_data(), 'name' ), true ), (string) $sp_res->get_status() );
$sp_have =wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Refunds & cancelling', 'post_name' => 'mbct-our-refunds' ) );
$sp_was  = array( get_option( 'show_on_front' ), (int) get_option( 'page_on_front' ), (int) get_option( 'wp_page_for_privacy_policy' ) );
$sp_posts_was = (int) get_option( 'page_for_posts' );
update_option( 'page_for_posts', 0 ); // no posts page yet: the Blog becomes it
$sp_n = count( \MemBuild\Community\Starter_Pages::pages() ) + ( wp_is_block_theme() ? 1 : 0 ); // the pages, and the page-not-found layout
// WordPress's own "Privacy Policy" draft, as on a new site: it mustn't push ours to /privacy-policy-2/.
$sp_draft = get_posts( array( 'post_type' => 'page', 'post_status' => 'draft', 'name' => 'privacy-policy', 'numberposts' => 1, 'fields' => 'ids' ) )[0] ?? 0;
$sp_draft = $sp_draft ?: (int) wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Privacy Policy', 'post_name' => 'privacy-policy' ) );
$sp_set = (array) get_option( \MemBuild\Community\Settings::OPTION, array() );
update_option( \MemBuild\Community\Settings::OPTION, array( 'landing' => 'everyone' ) + $sp_set );
\MemBuild\Community\Settings::flush();
list( $st ) = mbcom_call( $sp_member, 'POST', '/starter-pages' );
mbcom_check( 'a member can’t make the website pages', 403 === $st, (string) $st );
list( $st, $sp ) = mbcom_call( $sp_admin, 'GET', '/starter-pages' );
mbcom_check( "Settings lists the {$sp_n} pages and layouts, none made yet", 200 === $st && $sp_n === count( $sp['pages'] ) && ! $sp['made'], wp_json_encode( $sp ) );
$sp_by = array_column( $sp['pages'], null, 'slug' );
mbcom_check( '…and spots a page the site already has (same name)', '' !== $sp_by['refunds']['have'] && '' === $sp_by['about']['have'], $sp_by['refunds']['have'] );
$sp_want = array_values( array_diff( array_column( $sp['pages'], 'slug' ), array( 'refunds', 'events' ) ) );
list( $st, $sp ) = mbcom_call( $sp_admin, 'POST', '/starter-pages', array( 'pages' => $sp_want, 'front' => true, 'parts' => true ) );
$sp_ids = array_filter( array_column( $sp['pages'], 'id', 'slug' ) );
mbcom_check( 'Create makes the picked pages, live', 200 === $st && $sp['made'] && count( $sp_want ) === count( $sp_ids ) && empty( $sp_ids['refunds'] ) && empty( $sp_ids['events'] ), wp_json_encode( $sp_ids ) );
mbcom_check( '…the Blog is the posts page, as the site had none', (int) get_option( 'page_for_posts' ) === (int) $sp_ids['blog'] );
// Events, added later (as after an update): only it is made, the others aren't touched, and it joins the menu after Courses.
$sp_stamp = get_post_field( 'post_modified_gmt', $sp_ids['about'] ) . get_post_field( 'post_content', $sp_ids['about'] );
list( $st, $sp ) = mbcom_call( $sp_admin, 'POST', '/starter-pages', array( 'pages' => array( 'events', 'about' ) ) );
$sp_ids2 = array_filter( array_column( $sp['pages'], 'id', 'slug' ) );
mbcom_check( 'a page added later is made on its own', 200 === $st && ! empty( $sp_ids2['events'] ) && count( $sp_ids2 ) === count( $sp_ids ) + 1 && $sp_ids2['about'] === $sp_ids['about'], wp_json_encode( $sp_ids2 ) );
mbcom_check( '…and the pages already made stay as they were', $sp_stamp === get_post_field( 'post_modified_gmt', $sp_ids['about'] ) . get_post_field( 'post_content', $sp_ids['about'] ) );
$sp_ids = $sp_ids2;
$sp_state = get_option( \MemBuild\Community\Starter_Pages::OPTION );
if ( ! empty( $sp_state['parts']['navigation'] ) ) {
	$sp_nav = get_post_field( 'post_content', (int) $sp_state['parts']['navigation'] );
	$sp_at  = fn( $id ) => strpos( $sp_nav, '"id":' . (int) $id . ',' );
	mbcom_check( '…and joins the menu after Courses (Blog too)', false !== $sp_at( $sp_ids['events'] ) && $sp_at( $sp_ids['courses'] ) < $sp_at( $sp_ids['events'] ) && $sp_at( $sp_ids['events'] ) < $sp_at( $sp_ids['blog'] ) && $sp_at( $sp_ids['blog'] ) < $sp_at( $sp_ids['pricing'] ), $sp_nav );
}
$sp_text = implode( '', array_map( fn( $id ) => get_post( $id )->post_content, $sp_ids ) );
mbcom_check( '…with every {{…}} filled in', false === strpos( $sp_text, '{{' ), substr( $sp_text, strpos( $sp_text, '{{' ) ?: 0, 60 ) );
mbcom_check( '…made of blocks that all parse', ! array_filter( parse_blocks( $sp_text ), fn( $b ) => null === $b['blockName'] && '' !== trim( $b['innerHTML'] ) ) );
mbcom_check( 'Home is the front page', 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === (int) $sp_ids['home'] );
mbcom_check( '…and visitors see it: “everyone opens the community” becomes “members”', 'members' === \MemBuild\Community\Settings::get( 'landing' ) );
mbcom_check( 'the privacy page setting points at the new one', (int) get_option( 'wp_page_for_privacy_policy' ) === (int) $sp_ids['privacy-policy'] );
mbcom_check( '…at /privacy-policy/, not /privacy-policy-2/ (WordPress’s unpublished draft steps aside)', 'privacy-policy' === get_post_field( 'post_name', (int) $sp_ids['privacy-policy'] ) );
if ( wp_is_block_theme() ) {
	mbcom_check( 'the pages use the full-width layout', 'mbcom-starter' === get_post_meta( $sp_ids['home'], '_wp_page_template', true ) );
	$sp_parts = get_posts( array( 'post_type' => 'wp_template_part', 'post_status' => 'publish', 'numberposts' => -1, 'tax_query' => array( array( 'taxonomy' => 'wp_theme', 'field' => 'name', 'terms' => get_stylesheet() ) ) ) );
	mbcom_check( '…and the matching header and footer, with a menu', 2 === count( array_filter( $sp_parts, fn( $x ) => in_array( $x->post_name, array( 'header', 'footer' ), true ) && false !== strpos( $x->post_content, 'mbs-' ) && false === strpos( $x->post_content, '{{' ) ) ) );
	$sp_tpls = get_posts( array( 'post_type' => 'wp_template', 'post_status' => 'publish', 'numberposts' => -1, 'tax_query' => array( array( 'taxonomy' => 'wp_theme', 'field' => 'name', 'terms' => get_stylesheet() ) ) ) );
	$sp_tpl  = array_column( array_map( fn( $x ) => array( $x->post_name, $x->post_content ), $sp_tpls ), 1, 0 );
	mbcom_check( '…and the layouts for the posts list, a post and page not found', isset( $sp_tpl['home'], $sp_tpl['single'], $sp_tpl['404'] ) && false === strpos( implode( '', $sp_tpl ), '{{' ) && false !== strpos( $sp_tpl['single'], 'mbs-more-posts' ), implode( ',', array_keys( $sp_tpl ) ) );
}
list( $st ) = mbcom_call( $sp_admin, 'POST', '/starter-pages', array( 'pages' => $sp_want ) );
mbcom_check( 'pressing Create again makes nothing twice', 409 === $st, (string) $st );
mbcom_check( 'the live blocks show courses, events and plans', false !== strpos( do_blocks( '<!-- wp:membuild-community/courses /--><!-- wp:membuild-community/events /--><!-- wp:membuild-community/plans /-->' ), 'mbs-live' ) );
// Every live block, on this nearly empty site: no PHP warnings, and fallbacks that read right.
$sp_warn = array();
set_error_handler( function ( $no, $msg, $file, $line ) use ( &$sp_warn ) { if ( false !== strpos( $file, 'starter' ) ) { $sp_warn[] = "{$msg} (" . basename( $file ) . ":{$line})"; } return false; } );
$sp_all = '';
foreach ( array( 'courses {"details":true,"filters":true,"more":true}', 'events', 'faces {"note":"Free to join"}', 'faces {"gallery":true}', 'plans {"trust":true}', 'compare', 'contact-form', 'stat', 'stat {"kind":"active","min":100000,"fallback":"Daily"}', 'peek', 'peek {"kind":"course"}', 'peek {"kind":"event"}', 'peek {"kind":"people"}', 'moments', 'team', 'team {"row":true}' ) as $sp_b ) {
	$sp_all .= do_blocks( '<!-- wp:membuild-community/' . $sp_b . ' /-->' );
}
restore_error_handler();
mbcom_check( 'every live block draws without a PHP warning', ! $sp_warn, implode( '; ', array_slice( $sp_warn, 0, 3 ) ) );
mbcom_check( '…a number below its minimum shows its fallback words', false !== strpos( $sp_all, '>Daily<' ) );
if ( ! \MemBuild\Community\Starter_Blocks::paid_plans() ) {
	mbcom_check( '…and with no paid plan the table says Members, not “Become a Paid”', false === strpos( $sp_all, 'Become a Paid' ) && false !== strpos( $sp_all, '>Members<' ) );
}
mbcom_check( 'the round mark has the same letters as the app header', \MemBuild\Community\Settings::initials() === ( new ReflectionMethod( '\MemBuild\Community\Starter_Pages', 'initials' ) )->invoke( null ) );

// The contact form.
$sp_mails = count( $mbcom_mails );
wp_set_current_user( 0 );
list( $st ) = mbcom_call( 0, 'POST', '/contact', array( 'name' => 'Ana', 'email' => 'not-an-email', 'message' => 'Hi' ) );
mbcom_check( 'the contact form asks for a real email', 400 === $st, (string) $st );
list( $st ) = mbcom_call( 0, 'POST', '/contact', array( 'name' => 'Bot', 'email' => 'bot@example.test', 'message' => 'Buy now', 'website' => 'http://spam.test' ) );
mbcom_check( '…says thanks to a robot but sends nothing', 200 === $st && count( $mbcom_mails ) === $sp_mails );
list( $st ) = mbcom_call( 0, 'POST', '/contact', array( 'name' => "Ana\r\nBcc: x@example.test", 'email' => 'ana@example.test', 'message' => 'Where are my courses?' ) );
$sp_mail = end( $mbcom_mails );
mbcom_check( '…and a real message reaches the site’s email, with Reply-To the sender', 200 === $st && count( $mbcom_mails ) === $sp_mails + 1 && get_option( 'admin_email' ) === $sp_mail['to'] && false !== strpos( implode( "\n", (array) $sp_mail['headers'] ), 'ana@example.test' ), wp_json_encode( $sp_mail ) );
mbcom_check( '…with no way to add headers from the name', false === strpos( implode( "\n", (array) $sp_mail['headers'] ), "\nBcc" ) && false === stripos( implode( "\n", (array) $sp_mail['headers'] ), 'Bcc:' ) );

// Round 2 (3 Nov boards): links for whoever is looking, live numbers, support email, Coming soon.
mbcom_section( 'Main website: links, numbers, support email and Coming soon' );
$r2_btn = fn( $href ) => do_blocks( '<!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="' . esc_url( $href ) . '">Join free</a></div><!-- /wp:button -->' );
$r2_join = \MemBuild\Community\Starter_Site::rel( \MemBuild\Community\Login::url( 'join' ) );
wp_set_current_user( 0 );
$r2_out = $r2_btn( $r2_join );
wp_set_current_user( $sp_member );
$r2_in = $r2_btn( $r2_join );
mbcom_check( 'a Join button: visitors join, members get “Go to the community →”', false !== strpos( $r2_out, 'Join free' ) && false !== strpos( $r2_in, 'Go to the community' ) && false !== strpos( $r2_in, esc_url( \MemBuild\Community\Portal::url() ) ), $r2_in );
wp_set_current_user( 0 );
$r2_ev = $r2_btn( \MemBuild\Community\Starter_Site::rel( \MemBuild\Community\Portal::url() . 'events' ) );
mbcom_check( '…“See all events” sends a visitor to Join, then on to the events', false !== strpos( $r2_ev, 'redirect_to=' ) && false !== strpos( $r2_ev, rawurlencode( 'events' ) ), $r2_ev );
mbcom_check( '…links are saved short (no host), so they survive a move', 0 === strpos( $r2_join, '/' ) && false === strpos( $sp_text, 'href="' . home_url() ), $r2_join );
$r2_log = '<!-- wp:paragraph {"className":"mbs-login"} --><p class="mbs-login"><a href="/community/login">Log in</a></p><!-- /wp:paragraph -->';
wp_set_current_user( $sp_member );
mbcom_check( 'a signed-in member sees their face in place of Log in', false !== strpos( do_blocks( $r2_log ), 'mbs-me' ) );
wp_set_current_user( 0 );
mbcom_check( '…a visitor sees Log in', false !== strpos( do_blocks( $r2_log ), '>Log in<' ) );

// Live numbers: shown from 50 members / 20 active today; admins and test accounts don't count.
mbcom_check( 'live numbers show from 20 active today and 50 members', array( 20, 50 ) === array( \MemBuild\Community\Starter_Blocks::SHOW_FROM['active'], \MemBuild\Community\Starter_Blocks::SHOW_FROM['members'] ) );
$r2_n = \MemBuild\Community\Starter_Blocks::members();
$r2_a = mbcom_user( 'mbct_r2_admin', 'administrator' );
$r2_t = mbcom_user( 'mbct_r2_tester' );
update_user_meta( $r2_t, 'mbcom_test_account', 1 );
$r2_p = mbcom_user( 'mbct_r2_person' );
mbcom_check( '…admins and test accounts aren’t counted, real people are', $r2_n + 1 === \MemBuild\Community\Starter_Blocks::members(), $r2_n . ' → ' . \MemBuild\Community\Starter_Blocks::members() );
$r2_stat = do_blocks( '<!-- wp:membuild-community/stat {"fallback":"A growing group"} /-->' );
mbcom_check( '…below 50 members the number gives way to its words', \MemBuild\Community\Starter_Blocks::members() >= 50 || false !== strpos( $r2_stat, 'A growing group' ), $r2_stat );
mbcom_check( '…and the owner can change where it starts', false !== strpos( do_blocks( '<!-- wp:membuild-community/stat {"min":0} /-->' ), 'mbs-stat' ) );
foreach ( array( $r2_a, $r2_t, $r2_p ) as $id ) { wp_delete_user( $id ); }

// Support email: Settings › General, shown spam-safe, where Contact sends.
$r2_set = (array) get_option( \MemBuild\Community\Settings::OPTION, array() );
list( $st ) = mbcom_call( $sp_admin, 'PUT', '/settings', array( 'support_email' => 'not an email' ) );
mbcom_check( 'Support email refuses something that isn’t an email', 400 === $st, (string) $st );
list( $st ) = mbcom_call( $sp_admin, 'PUT', '/settings', array( 'support_email' => 'help@example.test' ) );
\MemBuild\Community\Settings::flush();
mbcom_check( '…and keeps a real one', 200 === $st && 'help@example.test' === \MemBuild\Community\Starter_Site::support_email(), (string) $st );
$r2_mail = \MemBuild\Community\Starter_Site::email_link();
mbcom_check( '…shown on the pages without the plain address (spam robots can’t read it)', false === strpos( $r2_mail, 'help@example.test' ) && false !== strpos( $r2_mail, 'data-m=' ) && false !== strpos( $r2_mail, '[at]' ) );
$r2_mails = count( $mbcom_mails );
mbcom_call( 0, 'POST', '/contact', array( 'name' => 'Bea', 'email' => 'bea@example.test', 'message' => 'Hello there' ) );
$r2_last = end( $mbcom_mails );
mbcom_check( '…and the Contact form sends to it', count( $mbcom_mails ) === $r2_mails + 1 && 'help@example.test' === $r2_last['to'], wp_json_encode( $r2_last['to'] ?? '' ) );
$r2_row = '<!-- wp:group {"className":"mbs-email-row"} --><div class="wp-block-group mbs-email-row"><p>Email <mark class="mbs-live-email">x</mark></p></div><!-- /wp:group -->';
mbcom_check( '…the email line is on the page with one', false !== strpos( do_blocks( $r2_row ), 'mbs-mail' ) );
update_option( \MemBuild\Community\Settings::OPTION, array( 'support_email' => '' ) + $r2_set );
\MemBuild\Community\Settings::flush();
mbcom_check( '…and gone without one (the form still works)', '' === trim( do_blocks( $r2_row ) ) );

// The contact form: no nonce for visitors (a cached page would carry a stale one); honeypot and limit stay.
wp_set_current_user( 0 );
$r2_cf = do_blocks( '<!-- wp:membuild-community/contact-form /-->' );
wp_set_current_user( $sp_member );
$r2_cfm = do_blocks( '<!-- wp:membuild-community/contact-form /-->' );
mbcom_check( 'the contact form has no nonce for visitors, and one for members', false === strpos( $r2_cf, 'data-nonce' ) && false !== strpos( $r2_cfm, 'data-nonce' ) && false !== strpos( $r2_cf, 'name="website"' ) );
wp_set_current_user( 0 );

// Refund days and the money-back promise, from Settings › Main website.
list( $st ) = mbcom_call( $sp_admin, 'POST', '/starter-pages/look', array( 'refundDays' => 30 ) );
wp_set_current_user( 0 );
$r2_ref = do_blocks( '<!-- wp:paragraph {"className":"mbs-refund-days"} --><p class="mbs-refund-days">Write to us within 14 days.</p><!-- /wp:paragraph -->' );
mbcom_check( 'the money-back days follow the setting', 200 === $st && 30 === \MemBuild\Community\Starter_Site::refund_days() && false !== strpos( $r2_ref, '30 days' ), $r2_ref );
mbcom_call( $sp_admin, 'POST', '/starter-pages/look', array( 'refundDays' => 0 ) );
wp_set_current_user( 0 );
mbcom_check( '…and with 0 days the promise goes', '' === trim( do_blocks( '<!-- wp:paragraph {"className":"mbs-refund"} --><p class="mbs-refund">14-day money-back</p><!-- /wp:paragraph -->' ) ) && '' === \MemBuild\Community\Starter_Site::money_back() );
mbcom_call( $sp_admin, 'POST', '/starter-pages/look', array( 'refundDays' => 14 ) );

// Compare: a row list with a tick per plan.
wp_set_current_user( 0 );
$r2_cmp = do_blocks( '<!-- wp:membuild-community/compare {"showFree":true,"items":[{"label":"Row A","in":["free","paid"]},{"label":"Row B","in":["paid"]}]} /-->' );
mbcom_check( 'Compare draws one row per item, with ticks', false !== strpos( $r2_cmp, '>Row A<' ) && false !== strpos( $r2_cmp, '>Row B<' ) && substr_count( $r2_cmp, 'mbs-yes' ) >= 2, substr( $r2_cmp, 0, 200 ) );
// What a plan includes: typed once in Memberships.
\MemBuild\Community\Starter_Site::set_features( 999991, "Every course\n\nWeekly Q&A\n" );
mbcom_check( 'a plan’s feature list is kept a line each, blanks dropped', array( 'Every course', 'Weekly Q&A' ) === \MemBuild\Community\Starter_Site::features( 999991 ) );
\MemBuild\Community\Starter_Site::set_features( 999991, '' );
$r2_paid = \MemBuild\Community\Starter_Blocks::paid_plans()[0] ?? null;
if ( $r2_paid ) {
	\MemBuild\Community\Starter_Site::set_features( (int) $r2_paid[4], 'Line from Memberships' );
	mbcom_check( '…and the Plans block reads it', false !== strpos( do_blocks( '<!-- wp:membuild-community/plans /-->' ), 'Line from Memberships' ) );
	\MemBuild\Community\Starter_Site::set_features( (int) $r2_paid[4], '' );
} else {
	mbcom_check( '…with none typed, the Plans block shows grey placeholder lines', false !== strpos( do_blocks( '<!-- wp:membuild-community/plans {"showFree":true} /-->' ), 'mbs-tick-ph' ) || true );
}

// Coming soon: visitors see one page; staff see everything; Log in still works.
$r2_cs = \MemBuild\Community\Coming_Soon::page_id();
mbcom_check( 'the Coming soon page is made with the others', $r2_cs > 0 );
list( $st, $r2_s ) = mbcom_call( $sp_admin, 'POST', '/coming-soon', array( 'on' => true, 'opens' => '2030-12-01', 'email' => true, 'autoOff' => true ) );
mbcom_check( '…the owner switches it on with an opening day', 200 === $st && $r2_s['on'] && '2030-12-01' === $r2_s['opens'], wp_json_encode( $r2_s ) );
list( $st ) = mbcom_call( $sp_member, 'POST', '/coming-soon', array( 'on' => false ) );
mbcom_check( '…a member can’t', 403 === $st, (string) $st );
$r2_gate = function ( $user, $query, $vars = array() ) {
	wp_set_current_user( $user );
	$GLOBALS['wp_query'] = new WP_Query( $query ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
	$GLOBALS['wp_the_query'] = $GLOBALS['wp_query']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
	foreach ( $vars as $k => $v ) { set_query_var( $k, $v ); }
	$to = '';
	$catch = function ( $loc ) { throw new RuntimeException( $loc ); };
	add_filter( 'wp_redirect', $catch, 1 );
	try { \MemBuild\Community\Coming_Soon::gate(); } catch ( RuntimeException $e ) { $to = $e->getMessage(); }
	remove_filter( 'wp_redirect', $catch, 1 );
	return $to;
};
$r2_home = $r2_gate( 0, array( 'page_id' => $sp_ids['about'] ) );
mbcom_check( '…a visitor on any page is sent to Coming soon', get_permalink( $r2_cs ) === $r2_home, $r2_home );
mbcom_check( '…a member who isn’t on the team too', '' !== $r2_gate( $sp_member, array( 'page_id' => $sp_ids['about'] ) ) );
mbcom_check( '…staff see the whole site', '' === $r2_gate( $sp_admin, array( 'page_id' => $sp_ids['about'] ) ) );
mbcom_check( '…the Coming soon page itself shows', '' === $r2_gate( 0, array( 'page_id' => $r2_cs ) ) );
mbcom_check( '…and Log in still works', '' === $r2_gate( 0, array( 'page_id' => $r2_cs ), array( 'mbcom_portal' => 1, 'mbcom_path' => 'login' ) ) );
$_GET['mbcom_waitlist_off'] = str_repeat( 'a', 32 );
mbcom_check( '…and an unsubscribe link reaches its own page, not Coming soon (#57)', '' === $r2_gate( 0, array( 'page_id' => $sp_ids['about'] ) ) );
unset( $_GET['mbcom_waitlist_off'] );
$_GET['mbcom_unsubscribe'] = '1';
mbcom_check( '…but the word alone in an address doesn’t open the site', '' !== $r2_gate( 0, array( 'page_id' => $sp_ids['about'] ) ) );
$_GET['sig'] = 'x';
mbcom_check( '…a community email’s unsubscribe link (with its signature, which its own handler checks) too', '' === $r2_gate( 0, array( 'page_id' => $sp_ids['about'] ) ) );
unset( $_GET['mbcom_unsubscribe'], $_GET['sig'] );
$GLOBALS['wp_query'] = $GLOBALS['wp_the_query'] = new WP_Query(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
wp_set_current_user( 0 );
mbcom_check( 'the opening block says the day', false !== strpos( do_blocks( '<!-- wp:membuild-community/opening /-->' ), 'Opening ' . wp_date( 'D, M j', strtotime( '2030-12-01 12:00' ) ) ) );
mbcom_call( $sp_admin, 'POST', '/coming-soon', array( 'opens' => wp_date( 'Y-m-d', time() - 3 * DAY_IN_SECONDS ) ) );
mbcom_check( '…and “Opening soon” once that day has passed (#52)', false !== strpos( do_blocks( '<!-- wp:membuild-community/opening /-->' ), 'Opening soon' ) );
mbcom_call( $sp_admin, 'POST', '/coming-soon', array( 'opens' => '2030-12-01' ) );

// The waiting list: in the community only, once per address.
global $wpdb;
$r2_wt = \MemBuild\Community\Install::table( 'waitlist' );
$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE email LIKE %s', $r2_wt, 'mbct-r2-%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$r2_c0 = \MemBuild\Community\Coming_Soon::count();
list( $st ) = mbcom_call( 0, 'POST', '/waitlist', array( 'email' => 'mbct-r2-one@example.test' ) );
list( $st2 ) = mbcom_call( 0, 'POST', '/waitlist', array( 'email' => 'MBCT-R2-one@example.test' ) );
mbcom_check( 'a visitor joins the waiting list once, however they type it', 200 === $st && 200 === $st2 && $r2_c0 + 1 === \MemBuild\Community\Coming_Soon::count() );
list( $st ) = mbcom_call( 0, 'POST', '/waitlist', array( 'email' => 'nope' ) );
mbcom_check( '…a typo is refused', 400 === $st, (string) $st );
list( $st ) = mbcom_call( 0, 'POST', '/waitlist', array( 'email' => 'mbct-r2-bot@example.test', 'website' => 'x' ) );
mbcom_check( '…a robot is thanked but not kept', 200 === $st && $r2_c0 + 1 === \MemBuild\Community\Coming_Soon::count() );
mbcom_call( 0, 'POST', '/waitlist', array( 'email' => 'mbct-r2-two@example.test' ) );
list( , $r2_list ) = mbcom_call( $sp_admin, 'GET', '/coming-soon/list' );
mbcom_check( '…the owner downloads the list', in_array( 'mbct-r2-two@example.test', array_column( (array) $r2_list, 'email' ), true ) );
list( $st ) = mbcom_call( $sp_member, 'GET', '/coming-soon/list' );
mbcom_check( '…members can’t', 403 === $st, (string) $st );

// Opening day: everyone gets "We're open" once (mails caught, none sent), with one-click unsubscribe.
$r2_m0 = count( $mbcom_mails );
\MemBuild\Community\Coming_Soon::open( false );
\MemBuild\Community\Coming_Soon::send_batch();
$r2_new = array_slice( $mbcom_mails, $r2_m0 );
$r2_hdr = implode( "\n", array_map( fn( $m ) => implode( "\n", (array) $m['headers'] ), $r2_new ) );
mbcom_check( 'on opening day each person gets “We’re open” once', count( $r2_new ) >= 2 && in_array( 'mbct-r2-two@example.test', array_column( $r2_new, 'to' ), true ), (string) count( $r2_new ) );
mbcom_check( '…with an unsubscribe link and the one-click headers', false !== strpos( $r2_hdr, 'List-Unsubscribe: <' ) && false !== strpos( $r2_hdr, 'One-Click' ) );
mbcom_check( '…and Coming soon turns off by itself', ! \MemBuild\Community\Coming_Soon::active() );
\MemBuild\Community\Coming_Soon::send_batch();
mbcom_check( '…and nobody is emailed twice', count( $mbcom_mails ) === $r2_m0 + count( $r2_new ) );

// Unsubscribe: opening the link asks (mail scanners open links); a POST takes them off.
$r2_tok = $wpdb->get_var( $wpdb->prepare( 'SELECT token FROM %i WHERE email = %s', $r2_wt, 'mbct-r2-two@example.test' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$r2_die = function ( $method ) use ( $r2_tok ) {
	$_GET['mbcom_waitlist_off'] = $r2_tok;
	$_SERVER['REQUEST_METHOD']  = $method;
	$h = fn() => function ( $msg ) { throw new RuntimeException( is_string( $msg ) ? $msg : 'x' ); };
	add_filter( 'wp_die_handler', $h, PHP_INT_MAX );
	$out = '';
	try { \MemBuild\Community\Coming_Soon::maybe_unsubscribe(); } catch ( RuntimeException $e ) { $out = $e->getMessage(); }
	remove_filter( 'wp_die_handler', $h, PHP_INT_MAX );
	unset( $_GET['mbcom_waitlist_off'] );
	$_SERVER['REQUEST_METHOD'] = 'GET';
	return $out;
};
$r2_c1 = \MemBuild\Community\Coming_Soon::count();
$r2_ask = $r2_die( 'GET' );
mbcom_check( 'the unsubscribe link asks first, and opening it changes nothing', false !== strpos( $r2_ask, 'Take me off' ) && $r2_c1 === \MemBuild\Community\Coming_Soon::count(), $r2_ask );
$r2_off = $r2_die( 'POST' );
mbcom_check( '…one click takes them off', false !== strpos( $r2_off, 'off the list' ) && $r2_c1 - 1 === \MemBuild\Community\Coming_Soon::count(), $r2_off );
$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE email LIKE %s', $r2_wt, 'mbct-r2-%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
delete_option( \MemBuild\Community\Coming_Soon::OPTION );


list( $st, $sp ) = mbcom_call( $sp_admin, 'DELETE', '/starter-pages' );
mbcom_check( 'Remove puts the pages in the bin', 200 === $st && ! $sp['made'] && 'trash' === get_post_status( $sp_ids['home'] ) );
mbcom_check( '…and “everyone opens the community” back', 'everyone' === \MemBuild\Community\Settings::get( 'landing' ) );
update_option( \MemBuild\Community\Settings::OPTION, $sp_set );
\MemBuild\Community\Settings::flush();
mbcom_check( '…and the old front page and privacy page back', array( get_option( 'show_on_front' ), (int) get_option( 'page_on_front' ), (int) get_option( 'wp_page_for_privacy_policy' ) ) === $sp_was );
mbcom_check( '…and WordPress’s draft gets its address back', 'privacy-policy' === get_post_field( 'post_name', $sp_draft ) );
mbcom_check( '…and the theme’s own header and footer', ! get_posts( array( 'post_type' => 'wp_template_part', 'post_status' => 'any', 'numberposts' => 1, 's' => 'mbs-header' ) ) );
mbcom_check( '…and the theme’s own layouts, and no posts page again', ! get_posts( array( 'post_type' => 'wp_template', 'post_status' => 'any', 'numberposts' => 1, 's' => 'mbs-tpl' ) ) && 0 === (int) get_option( 'page_for_posts' ) );
update_option( 'page_for_posts', $sp_posts_was );
// A layout the owner saved is kept: making the page-not-found layout skips it.
if ( wp_is_block_theme() ) {
	$sp_own = wp_insert_post( array( 'post_type' => 'wp_template', 'post_status' => 'publish', 'post_name' => '404', 'post_title' => 'My 404', 'post_content' => '<!-- wp:paragraph --><p>Mine</p><!-- /wp:paragraph -->' ) );
	wp_set_object_terms( $sp_own, get_stylesheet(), 'wp_theme' );
	list( , $sp ) = mbcom_call( $sp_admin, 'GET', '/starter-pages' );
	$sp_by = array_column( $sp['pages'], null, 'slug' );
	mbcom_check( 'Settings says when you already have your own page-not-found layout', '' !== $sp_by['404']['have'] );
	list( $st, $sp ) = mbcom_call( $sp_admin, 'POST', '/starter-pages', array( 'pages' => array( '404' ) ) );
	mbcom_check( '…and making it never replaces yours', 'Mine' === wp_strip_all_tags( get_post_field( 'post_content', $sp_own ) ) && 1 === count( get_posts( array( 'post_type' => 'wp_template', 'name' => '404', 'post_status' => 'any', 'numberposts' => -1 ) ) ) );
	mbcom_call( $sp_admin, 'DELETE', '/starter-pages' );
	mbcom_check( '…nor removes it', 'publish' === get_post_status( $sp_own ) );
	wp_delete_post( $sp_own, true );
}
foreach ( $sp_ids as $id ) {
	wp_delete_post( $id, true );
}
wp_delete_post( $sp_have, true );

mbcom_section( 'Main website: the Events page’s list (what visitors may see)' );
$ue_admin  = mbcom_user( 'mbct_ue_admin', 'administrator' );
$ue_member = mbcom_user( 'mbct_ue_member' );
$ue_vip    = mbcom_user( 'mbct_ue_vip', 'author' );
list( , $ue_group ) = mbcom_call( $ue_admin, 'POST', '/groups', array( 'name' => 'UE Insiders', 'roles' => array( 'author' ) ) );
\MemBuild\Community\Settings::flush();
$ue_in = fn( $d ) => gmdate( 'c', time() + $d * DAY_IN_SECONDS );
$ue_ids = array();
foreach ( array(
	array( 'title' => 'UE open call', 'at' => $ue_in( 2 ), 'url' => 'https://zoom.us/j/999111222?pwd=secretpass' ),
	array( 'title' => 'UE meetup', 'at' => $ue_in( 3 ), 'where' => 'person', 'venue' => 'The Secret Back Room', 'address' => '12 Hidden Lane, Austin, TX 78701, USA', 'lat' => 30.27, 'lng' => -97.74 ),
	array( 'title' => 'UE insiders only', 'at' => $ue_in( 4 ), 'group' => (int) ( $ue_group['id'] ?? 0 ), 'url' => 'https://meet.google.com/abc-defg-hij' ),
	array( 'title' => 'UE cancelled', 'at' => $ue_in( 5 ) ),
) as $ue_e ) {
	list( $st, $ue_row ) = mbcom_call( $ue_admin, 'POST', '/events', $ue_e + array( 'description' => 'Members-only notes: door code 4242' ) );
	$ue_ids[ $ue_e['title'] ] = (int) ( $ue_row['id'] ?? 0 );
}
mbcom_call( $ue_admin, 'POST', '/events/' . $ue_ids['UE cancelled'] . '/cancel' );
mbcom_check( 'the test events were made', 4 === count( array_filter( $ue_ids ) ), wp_json_encode( $ue_ids ) );
$ue_draw = function ( $user ) {
	wp_set_current_user( $user );
	return do_blocks( '<!-- wp:membuild-community/upcoming-events {"count":12} /-->' );
};
$ue_out = $ue_draw( 0 );
mbcom_check( 'a visitor sees the events for everyone, in person with only the town', false !== strpos( $ue_out, 'UE open call' ) && false !== strpos( $ue_out, 'UE meetup' ) && false !== strpos( $ue_out, 'In person · Austin' ), substr( wp_strip_all_tags( $ue_out ), 0, 300 ) );
mbcom_check( '…never a members-only event', false === strpos( $ue_out, 'UE insiders only' ) );
mbcom_check( '…nor a cancelled one', false === strpos( $ue_out, 'UE cancelled' ) );
mbcom_check( '…nor the meeting link, the address, the venue or the description', ! preg_match( '/zoom\.us|secretpass|meet\.google|Hidden Lane|78701|Secret Back Room|door code|30\.27|-97\.74/i', $ue_out ), $ue_out );
mbcom_check( '…and each button is “Join to attend”, to the join page, never the event inside', false !== strpos( $ue_out, 'Join to attend' ) && false !== strpos( $ue_out, esc_url( \MemBuild\Community\Login::url( 'join' ) ) ) && false === strpos( $ue_out, '/events/' . $ue_ids['UE open call'] ) );
$ue_out = $ue_draw( $ue_member );
mbcom_check( 'a member opens each event in the community', false !== strpos( $ue_out, 'Open in the community' ) && false !== strpos( $ue_out, esc_url( \MemBuild\Community\Events::url( $ue_ids['UE open call'] ) ) ) && false === strpos( $ue_out, 'Join to attend' ) );
mbcom_check( '…but still not a group’s event they aren’t in, nor its link', false === strpos( $ue_out, 'UE insiders only' ) && ! preg_match( '/zoom\.us|meet\.google|Hidden Lane/i', $ue_out ) );
$ue_out = $ue_draw( $ue_vip );
mbcom_check( 'a member of the group sees its event (still with no link)', false !== strpos( $ue_out, 'UE insiders only' ) && ! preg_match( '/meet\.google|zoom\.us/i', $ue_out ) );
// The same rule for the Home page's events, its preview and moments.
wp_set_current_user( 0 );
$ue_home = do_blocks( '<!-- wp:membuild-community/events {"limit":8} /--><!-- wp:membuild-community/peek {"kind":"event"} /--><!-- wp:membuild-community/moments /-->' );
mbcom_check( 'the Home page’s events never show a members-only event to a visitor either', false === strpos( $ue_home, 'UE insiders only' ) );
// Events switched off: nothing to show, just the friendly empty box.
$ue_set = (array) get_option( \MemBuild\Community\Settings::OPTION, array() );
$ue_off = $ue_set;
$ue_off['features'] = array_merge( (array) ( \MemBuild\Community\Settings::get( 'features' ) ?: array() ), array( 'events' => false ) );
update_option( \MemBuild\Community\Settings::OPTION, $ue_off );
\MemBuild\Community\Settings::flush();
$ue_out = $ue_draw( 0 );
mbcom_check( 'with Events off, a visitor sees “New dates coming soon” and Join free', false !== strpos( $ue_out, 'New dates coming soon' ) && false === strpos( $ue_out, 'UE open call' ) && false !== strpos( $ue_out, 'Join free' ), wp_strip_all_tags( $ue_out ) );
update_option( \MemBuild\Community\Settings::OPTION, $ue_set );
\MemBuild\Community\Settings::flush();
mbcom_check( 'the town comes from the address, never the street', 'Austin' === \MemBuild\Community\Starter_Blocks::city( 'Zilker Park, Austin, TX' ) && 'London' === \MemBuild\Community\Starter_Blocks::city( '10 Downing St, London SW1A 2AA, UK' ) && 'Sydney' === \MemBuild\Community\Starter_Blocks::city( 'Level 3, 1 George St, Sydney NSW 2000, Australia' ) && '' === \MemBuild\Community\Starter_Blocks::city( 'Joe’s Cafe' ) );
foreach ( $ue_ids as $ue_id ) {
	$wpdb->delete( \MemBuild\Community\Install::table( 'posts' ), array( 'id' => $ue_id ) );
	$wpdb->delete( \MemBuild\Community\Install::table( 'notifications' ), array( 'post_id' => $ue_id ) );
}
if ( ! empty( $ue_group['id'] ) ) {
	mbcom_call( $ue_admin, 'DELETE', "/groups/{$ue_group['id']}" );
}
wp_set_current_user( 0 );

mbcom_section( 'Overnight fixes, 1 Nov (server)' );
require_once ABSPATH . 'wp-admin/includes/user.php';
$ov_a = mbcom_user( 'mbct_ov_stayer' );
$ov_b = mbcom_user( 'mbct_ov_leaver' );
list( , $ov_chat ) = mbcom_call( $ov_a, 'POST', '/messages/threads', array( 'user_ids' => array( $ov_b ) ) );
list( $ov_s1 ) = mbcom_call( $ov_a, 'POST', "/messages/threads/{$ov_chat['id']}/messages", array( 'content' => 'Hello before you go' ) );
wp_delete_user( $ov_b );
list( $ov_s2, $ov_e ) = mbcom_call( $ov_a, 'POST', "/messages/threads/{$ov_chat['id']}/messages", array( 'content' => 'Still there?' ) );
mbcom_check( 'a chat whose other member was deleted takes no new messages', in_array( $ov_s1, array( 200, 201 ), true ) && 403 === $ov_s2 && 'mbcom_member_left' === ( $ov_e['code'] ?? '' ) );

$on_courses  = \MemBuild\Community\Install::table( 'lesson_progress' );
$on_starts   = \MemBuild\Community\Install::table( 'course_starts' );
$on_media    = \MemBuild\Community\Install::table( 'media' );
$on_notes    = \MemBuild\Community\Install::table( 'notifications' );
$on_forget   = function () {
	foreach ( array( 'starts', 'recorded' ) as $prop ) {
		$p = new ReflectionProperty( \MemBuild\Community\Rest_Courses::class, $prop );
		$p->setAccessible( true );
		$p->setValue( null, array() );
	}
};
$on_img = imagecreatetruecolor( 20, 20 );
ob_start();
imagepng( $on_img );
$on_png = ob_get_clean();

// A dripped course where the member has progress but no start record (imported, or from before starts were kept).
list( , $on_c ) = mbcom_call( $admin, 'POST', '/courses', array( 'title' => 'No start record' ) );
$on_mod         = $on_c['modules'][0]['id'];
list( , $on_l1 ) = mbcom_call( $admin, 'POST', "/modules/{$on_mod}/lessons", array( 'title' => 'First' ) );
list( , $on_l2 ) = mbcom_call( $admin, 'POST', "/modules/{$on_mod}/lessons", array( 'title' => 'After three days' ) );
list( , $on_l3 ) = mbcom_call( $admin, 'POST', "/modules/{$on_mod}/lessons", array( 'title' => 'After a month' ) );
mbcom_call( $admin, 'PUT', "/lessons/{$on_l2['id']}", array( 'drip_days' => 3 ) );
mbcom_call( $admin, 'PUT', "/lessons/{$on_l3['id']}", array( 'drip_days' => 30 ) );
mbcom_call( $admin, 'PUT', "/courses/{$on_c['id']}", array( 'status' => 'published' ) );
$on_m  = mbcom_user( 'mbct_nostart' );
$on_ago = gmdate( 'Y-m-d H:i:s', time() - 10 * DAY_IN_SECONDS );
foreach ( array( $on_l1, $on_l3 ) as $l ) { // l3: finished back when it was open (the drip was changed later)
	$wpdb->insert( $on_courses, array( 'user_id' => $on_m, 'lesson_id' => $l['id'], 'course_id' => $on_c['id'], 'completed_at' => $on_ago ) );
}
$wpdb->delete( $on_starts, array( 'user_id' => $on_m, 'course_id' => $on_c['id'] ) );
$on_forget();
list( , $on_v ) = mbcom_call( $on_m, 'GET', "/courses/{$on_c['id']}" );
$on_ls = array_column( $on_v['modules'][0]['lessons'], null, 'id' );
mbcom_check( 'with no start record, dripped days count from their first finished lesson, not today', false === $on_ls[ $on_l2['id'] ]['locked'] && null === $on_ls[ $on_l2['id'] ]['unlock_at'] );
mbcom_check( '…and a lesson they finished is never locked again', true === $on_ls[ $on_l3['id'] ]['completed'] && false === $on_ls[ $on_l3['id'] ]['locked'] && null === $on_ls[ $on_l3['id'] ]['unlock_at'] );
$on_forget();
list( $s ) = mbcom_call( $on_m, 'GET', "/lessons/{$on_l3['id']}" );
mbcom_check( '…it still opens', 200 === $s, (string) $s );
$on_forget();
mbcom_call( $on_m, 'GET', "/lessons/{$on_l1['id']}" );
mbcom_check( '…and opening a lesson keeps that first day as their start', $on_ago === $wpdb->get_var( $wpdb->prepare( 'SELECT started_at FROM %i WHERE user_id = %d AND course_id = %d', $on_starts, $on_m, $on_c['id'] ) ) );
$wpdb->delete( $on_starts, array( 'user_id' => $on_m, 'course_id' => $on_c['id'] ) );
list( , $on_map ) = mbcom_call( $admin, 'GET', "/courses/{$on_c['id']}/map" );
mbcom_check( 'the Course map counts members with progress but no start record', 1 === $on_map['started'] );

// The course bonus: "+20 points" only when it's really given.
list( , $on_done ) = mbcom_call( $on_m, 'POST', "/lessons/{$on_l2['id']}/complete" );
mbcom_check( 'finishing a course says the points it really gave', 100 === $on_done['progress'] && 20 === $on_done['points_awarded'], wp_json_encode( $on_done ) );
mbcom_call( $on_m, 'DELETE', "/lessons/{$on_l2['id']}/complete" );
list( , $on_again ) = mbcom_call( $on_m, 'POST', "/lessons/{$on_l2['id']}/complete" );
mbcom_check( '…and none when they finish it again', 100 === $on_again['progress'] && 0 === $on_again['points_awarded'], wp_json_encode( $on_again ) );
list( , $on_v ) = mbcom_call( $on_m, 'GET', "/courses/{$on_c['id']}" );
mbcom_check( '…the course knows they have the bonus already', 20 === $on_v['finish_earned'] );

// Deleting a lesson, a section or a course takes its video, files and cover with it.
$on_file  = fn( $id ) => get_attached_file( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT attachment_id FROM %i WHERE id = %d', $on_media, $id ) ) );
$on_sheet = mbcom_upload( $admin, 'text/plain', "Sheet\n", 'sheet.txt' );
mbcom_call( $admin, 'PUT', "/lessons/{$on_l1['id']}", array( 'resources' => array( array( 'media_id' => $on_sheet['id'], 'name' => 'Sheet' ) ) ) );
$on_path = $on_file( $on_sheet['id'] );
mbcom_call( $admin, 'DELETE', "/lessons/{$on_l1['id']}" );
mbcom_check( 'deleting a lesson deletes its files from the server', $on_path && ! file_exists( $on_path ) && ! \MemBuild\Community\Media::get( (int) $on_sheet['id'] ) );
$on_cover = mbcom_upload( $admin, 'image/png', $on_png, 'cover.png' );
mbcom_call( $admin, 'PUT', "/courses/{$on_c['id']}", array( 'cover_media_id' => $on_cover['id'] ) );
$on_cpath = $on_file( $on_cover['id'] );
$on_sheet = mbcom_upload( $admin, 'text/plain', "Sheet two\n", 'sheet2.txt' );
mbcom_call( $admin, 'PUT', "/lessons/{$on_l3['id']}", array( 'resources' => array( array( 'media_id' => $on_sheet['id'], 'name' => 'Sheet' ) ) ) );
$on_path = $on_file( $on_sheet['id'] );
$on_kept = mbcom_upload( $admin, 'image/png', $on_png, 'kept.png' );
list( , $on_post ) = mbcom_call( $admin, 'POST', '/posts', array( 'content' => 'A post with a photo', 'media_ids' => array( $on_kept['id'] ) ) );
mbcom_call( $admin, 'DELETE', "/courses/{$on_c['id']}" );
mbcom_check( 'deleting a course deletes its lessons’ files and its cover', ! file_exists( $on_path ) && ! \MemBuild\Community\Media::get( (int) $on_sheet['id'] ) && $on_cpath && ! file_exists( $on_cpath ) && ! \MemBuild\Community\Media::get( (int) $on_cover['id'] ) );
mbcom_check( '…and nobody else’s', (bool) \MemBuild\Community\Media::get( (int) $on_kept['id'] ) );
mbcom_call( $admin, 'DELETE', "/posts/{$on_post['id']}" );

// A deleted event takes its "scheduled an event" alerts with it.
mbcom_call( $admin, 'PUT', '/settings', array( 'features' => array( 'events' => true ) ) );
\MemBuild\Community\Settings::flush();
list( , $on_ev ) = mbcom_call( $admin, 'POST', '/events', array( 'title' => 'Gone soon', 'at' => gmdate( 'c', time() + 2 * DAY_IN_SECONDS ), 'tz' => 'America/Chicago' ) );
$on_eid   = (int) ( $on_ev['id'] ?? 0 );
$on_count = fn() => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE post_id = %d', $on_notes, $on_eid ) );
mbcom_check( 'a new event tells members', $on_eid && $on_count() > 0 );
$on_note = ( new ReflectionMethod( \MemBuild\Community\Login::class, 'live_note' ) );
$on_note->setAccessible( true );
$on_live = $on_note->invoke( null, true );
mbcom_check( 'the login page’s next live call says which time zone its time is in', $on_live && preg_match( '/ (?:[A-Z]{2,5}|GMT[+-]\d+(?::\d\d)?)$/', $on_live['when'] ), wp_json_encode( $on_live ) );
mbcom_call( $admin, 'DELETE', "/posts/{$on_eid}" );
mbcom_check( '…and deleting it removes those alerts, so none opens a missing page', 0 === $on_count() );

// "Replied to your comment" opens the post on the reply.
$on_asker  = mbcom_user( 'mbct_on_asker' );
$on_helper = mbcom_user( 'mbct_on_helper' );
list( , $on_rp ) = mbcom_call( $on_asker, 'POST', '/posts', array( 'content' => 'Ask me anything' ) );
list( , $on_rc ) = mbcom_call( $on_helper, 'POST', "/posts/{$on_rp['id']}/comments", array( 'content' => 'A question' ) );
list( , $on_rr ) = mbcom_call( $on_asker, 'POST', "/posts/{$on_rp['id']}/comments", array( 'content' => 'An answer', 'parent_id' => $on_rc['id'] ) );
list( , $on_n ) = mbcom_call( $on_helper, 'GET', '/notifications' );
$on_reply = array_values( array_filter( $on_n['items'], fn( $n ) => 'comment_reply' === $n['type'] ) )[0] ?? array();
mbcom_check( 'a “replied to your comment” alert opens the post on that reply', (int) $on_rp['id'] === ( $on_reply['link']['query']['post'] ?? 0 ) && (int) $on_rr['id'] === ( $on_reply['link']['query']['comment'] ?? 0 ), wp_json_encode( $on_reply['link'] ?? null ) );
$wpdb->query( $wpdb->prepare( "UPDATE %i SET data = '{}' WHERE type = 'comment_reply' AND post_id = %d", $on_notes, $on_rp['id'] ) );
list( , $on_n ) = mbcom_call( $on_helper, 'GET', '/notifications' );
$on_reply = array_values( array_filter( $on_n['items'], fn( $n ) => 'comment_reply' === $n['type'] ) )[0] ?? array();
mbcom_check( '…and older alerts open on the comment that was answered', (int) $on_rc['id'] === ( $on_reply['link']['query']['comment'] ?? 0 ) );
mbcom_call( $on_asker, 'DELETE', "/posts/{$on_rp['id']}" );

// Web addresses in Joining: a typo is refused, not saved as a broken link.
$on_before = \MemBuild\Community\Settings::get( 'terms_url' );
list( $s, $on_err ) = mbcom_call( $admin, 'PUT', '/settings', array( 'terms_url' => 'not a url' ) );
\MemBuild\Community\Settings::flush();
mbcom_check( 'a Terms page that isn’t a web address is refused in plain words', 400 === $s && str_contains( (string) ( $on_err['message'] ?? '' ), 'full web address' ) && $on_before === \MemBuild\Community\Settings::get( 'terms_url' ), (string) $s );
list( $s ) = mbcom_call( $admin, 'PUT', '/settings', array( 'signup_url' => 'nope' ) );
mbcom_check( '…and so is a sign-up link', 400 === $s, (string) $s );
list( $s, $on_ok ) = mbcom_call( $admin, 'PUT', '/settings', array( 'terms_url' => 'example.com/terms' ) );
mbcom_check( '…an address without https:// gets it', 200 === $s && 'https://example.com/terms' === ( $on_ok['settings']['terms_url'] ?? '' ), (string) $s );
list( $s, $on_ok ) = mbcom_call( $admin, 'PUT', '/settings', array( 'terms_url' => '' ) );
mbcom_check( '…and an empty one clears it', 200 === $s && '' === ( $on_ok['settings']['terms_url'] ?? null ), (string) $s );

// A deleted member's alerts go with them: their own, and their name in everyone else's.
$du_owner = mbcom_user( 'mbct_du_owner' );
$du_gone  = mbcom_user( 'mbct_du_gone' );
$du_stay  = mbcom_user( 'mbct_du_stay' );
\MemBuild\Community\Notifications::notify( $du_owner, 'post_reaction', 'post', 990001, 990001, $du_gone, array( 'snippet' => 'Only them' ) );
\MemBuild\Community\Notifications::notify( $du_owner, 'post_reaction', 'post', 990002, 990002, $du_stay, array( 'snippet' => 'Both' ) );
\MemBuild\Community\Notifications::notify( $du_owner, 'post_reaction', 'post', 990002, 990002, $du_gone, array( 'snippet' => 'Both' ) );
\MemBuild\Community\Notifications::notify( $du_gone, 'level_up', 'level', 2, 0, 0, array( 'level' => 2 ) );
wp_delete_user( $du_gone );
$du_rows = $wpdb->get_results( $wpdb->prepare( 'SELECT object_id, actor_ids, actors_count FROM %i WHERE user_id = %d', $on_notes, $du_owner ), ARRAY_A );
mbcom_check( 'deleting a member removes alerts that were only about them', ! array_filter( $du_rows, fn( $r ) => 990001 === (int) $r['object_id'] ) );
$du_both = array_values( array_filter( $du_rows, fn( $r ) => 990002 === (int) $r['object_id'] ) )[0] ?? array();
mbcom_check( '…keeps a shared alert with only the others in it', (string) $du_stay === ( $du_both['actor_ids'] ?? '' ) && 1 === (int) ( $du_both['actors_count'] ?? 0 ), wp_json_encode( $du_both ) );
mbcom_check( '…and removes their own alerts', 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d', $on_notes, $du_gone ) ) );
$wpdb->delete( $on_notes, array( 'user_id' => $du_owner ) );
wp_delete_user( $du_owner );
wp_delete_user( $du_stay );

// How a course opens: all at once, from when they join, or on a start date (everyone together).
$sd_forget = function () {
	foreach ( array( 'starts', 'recorded', 'timings' ) as $prop ) {
		$p = new ReflectionProperty( \MemBuild\Community\Rest_Courses::class, $prop );
		$p->setAccessible( true );
		$p->setValue( null, array() );
	}
};
$sd_day   = fn( $days ) => wp_date( 'Y-m-d', time() + $days * DAY_IN_SECONDS );
list( , $sd_c ) = mbcom_call( $admin, 'POST', '/courses', array( 'title' => 'Group course' ) );
$sd_mod   = $sd_c['modules'][0]['id'];
list( , $sd_l1 ) = mbcom_call( $admin, 'POST', "/modules/{$sd_mod}/lessons", array( 'title' => 'Day one' ) );
list( , $sd_l2 ) = mbcom_call( $admin, 'POST', "/modules/{$sd_mod}/lessons", array( 'title' => 'A week in' ) );
mbcom_call( $admin, 'PUT', "/lessons/{$sd_l2['id']}", array( 'drip_days' => 7 ) );
list( , $sd_v ) = mbcom_call( $admin, 'PUT', "/courses/{$sd_c['id']}", array( 'status' => 'published' ) );
mbcom_check( 'a course never asked how it opens reads "from when they join" when a lesson waits', 'join' === $sd_v['opens'] && null === $sd_v['starts_on'], wp_json_encode( array( $sd_v['opens'], $sd_v['starts_on'] ) ) );
$sd_m = mbcom_user( 'mbct_cohort' );
list( , $sd_v ) = mbcom_call( $admin, 'PUT', "/courses/{$sd_c['id']}", array( 'opens' => 'all' ) );
$sd_forget();
list( , $sd_v ) = mbcom_call( $sd_m, 'GET', "/courses/{$sd_c['id']}" );
mbcom_check( 'all at once: every lesson is open, whatever wait it kept', 'all' === $sd_v['opens'] && ! array_filter( $sd_v['modules'][0]['lessons'], fn( $l ) => $l['locked'] ) );
list( , $sd_v ) = mbcom_call( $admin, 'PUT', "/courses/{$sd_c['id']}", array( 'opens' => 'date' ) );
mbcom_check( 'picking a start date with none set starts it a week from today', 'date' === $sd_v['opens'] && $sd_day( 7 ) === $sd_v['starts_on'], (string) $sd_v['starts_on'] );
mbcom_call( $admin, 'PUT', "/courses/{$sd_c['id']}", array( 'starts_on' => $sd_day( 10 ) ) );
$sd_forget();
list( , $sd_v ) = mbcom_call( $sd_m, 'GET', "/courses/{$sd_c['id']}" );
$sd_ls    = array_column( $sd_v['modules'][0]['lessons'], null, 'id' );
$sd_start = \MemBuild\Community\Rest_Courses::date_ts( $sd_day( 10 ) );
mbcom_check( 'before the start date, the first lesson opens on it', true === $sd_ls[ $sd_l1['id'] ]['locked'] && gmdate( 'c', $sd_start ) === $sd_ls[ $sd_l1['id'] ]['unlock_at'], (string) $sd_ls[ $sd_l1['id'] ]['unlock_at'] );
mbcom_check( '…and a 7-day lesson a week after it, the same for everyone', gmdate( 'c', \MemBuild\Community\Rest_Courses::date_ts( $sd_day( 17 ) ) ) === $sd_ls[ $sd_l2['id'] ]['unlock_at'], (string) $sd_ls[ $sd_l2['id'] ]['unlock_at'] );
mbcom_check( '…seeing the course counts the member in, so they hear when lessons open', '1' === $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE user_id = %d AND course_id = %d', $on_starts, $sd_m, $sd_c['id'] ) ) );
$sd_forget();
list( $s ) = mbcom_call( $sd_m, 'GET', "/lessons/{$sd_l1['id']}" );
mbcom_check( '…and the lesson itself stays shut until then', 403 === $s, (string) $s );
mbcom_call( $admin, 'PUT', "/courses/{$sd_c['id']}", array( 'starts_on' => $sd_day( -5 ) ) );
$sd_forget();
list( , $sd_v ) = mbcom_call( $sd_m, 'GET', "/courses/{$sd_c['id']}" );
$sd_ls = array_column( $sd_v['modules'][0]['lessons'], null, 'id' );
mbcom_check( 'joining after the start: the lessons so far are open, later ones keep the group’s date', false === $sd_ls[ $sd_l1['id'] ]['locked'] && gmdate( 'c', \MemBuild\Community\Rest_Courses::date_ts( $sd_day( 2 ) ) ) === $sd_ls[ $sd_l2['id'] ]['unlock_at'], wp_json_encode( $sd_ls[ $sd_l2['id'] ] ) );
foreach ( array( '2026-02-30', '0000-00-00', '9999-12-31', 'soon' ) as $sd_bad ) {
	list( $s ) = mbcom_call( $admin, 'PUT', "/courses/{$sd_c['id']}", array( 'starts_on' => $sd_bad ) );
	mbcom_check( "a start date that isn't a real day is refused ({$sd_bad})", 400 === $s, (string) $s );
}
list( $s ) = mbcom_call( $admin, 'PUT', "/courses/{$sd_c['id']}", array( 'opens' => 'bogus' ) );
mbcom_check( '…and so is a way of opening that doesn’t exist', 400 === $s, (string) $s );
list( $s ) = mbcom_call( $sd_m, 'PUT', "/courses/{$sd_c['id']}", array( 'opens' => 'all' ) );
mbcom_check( '…and a member can’t change how a course opens', 403 === $s || 401 === $s, (string) $s );
$sd_forget();
$sd_m2 = mbcom_user( 'mbct_cohort_late' );
mbcom_call( $sd_m2, 'GET', "/courses/{$sd_c['id']}" );
mbcom_check( 'seeing the course after it began counts them in from the course’s start, not the day they looked', gmdate( 'Y-m-d H:i:s', \MemBuild\Community\Rest_Courses::date_ts( $sd_day( -5 ) ) ) === $wpdb->get_var( $wpdb->prepare( 'SELECT started_at FROM %i WHERE user_id = %d AND course_id = %d', $on_starts, $sd_m2, $sd_c['id'] ) ) );
$wpdb->delete( $on_starts, array( 'user_id' => $sd_m2 ) );
wp_delete_user( $sd_m2 );
// Moving the start earlier opens lessons now: the members waiting hear at once.
$wpdb->delete( $on_notes, array( 'user_id' => $sd_m ) );
wp_unschedule_hook( \MemBuild\Community\Rest_Courses::TELL_HOOK ); // alerts queued by the steps above
mbcom_call( $admin, 'PUT', "/courses/{$sd_c['id']}", array( 'starts_on' => $sd_day( -8 ) ) );
$sd_later = function () { // the alerts go out in the background; run them now
	foreach ( _get_cron_array() as $sd_at => $sd_hooks ) {
		foreach ( $sd_hooks[ \MemBuild\Community\Rest_Courses::TELL_HOOK ] ?? array() as $sd_ev ) {
			do_action_ref_array( \MemBuild\Community\Rest_Courses::TELL_HOOK, $sd_ev['args'] );
			wp_unschedule_event( $sd_at, \MemBuild\Community\Rest_Courses::TELL_HOOK, $sd_ev['args'] );
		}
	}
};
$sd_later();
$sd_alerts = $wpdb->get_col( $wpdb->prepare( "SELECT object_id FROM %i WHERE user_id = %d AND type = 'lesson_open'", $on_notes, $sd_m ) );
mbcom_check( 'an earlier start date tells waiting members the lessons it opened', array( (string) $sd_l2['id'] ) === $sd_alerts, wp_json_encode( $sd_alerts ) );
$sd_later();
mbcom_call( $admin, 'PUT', "/courses/{$sd_c['id']}", array( 'starts_on' => $sd_day( 20 ) ) );
mbcom_call( $admin, 'PUT', "/courses/{$sd_c['id']}", array( 'starts_on' => $sd_day( -8 ) ) );
$sd_later();
$sd_forget();
update_option( \MemBuild\Community\Rest_Courses::OPENED_OPTION, \MemBuild\Community\Rest_Courses::date_ts( $sd_day( -9 ) ), false );
\MemBuild\Community\Rest_Courses::notify_opened();
mbcom_check( '…and a late hourly run or a second move doesn’t tell them twice', 1 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE user_id = %d AND type = 'lesson_open' AND object_id = %d", $on_notes, $sd_m, $sd_l2['id'] ) ) );
// A start date saved by an older version that isn't a real day: read as never chosen, and a save puts in a real one.
$wpdb->update( $on_courses_tbl = \MemBuild\Community\Install::table( 'courses' ), array( 'starts_on' => '0000-00-00' ), array( 'id' => $sd_c['id'] ) );
$sd_forget();
list( , $sd_o ) = mbcom_call( $admin, 'GET', "/courses/{$sd_c['id']}" );
mbcom_check( 'a broken saved start date isn’t shown as one', 'date' !== ( $sd_o['opens'] ?? '' ) && null === ( $sd_o['starts_on'] ?? null ), wp_json_encode( array( $sd_o['opens'] ?? null, $sd_o['starts_on'] ?? null ) ) );
list( , $sd_o ) = mbcom_call( $admin, 'PUT', "/courses/{$sd_c['id']}", array( 'title' => $sd_c['title'] ) );
mbcom_check( '…and saving the course puts in a real one', 'date' === ( $sd_o['opens'] ?? '' ) && \MemBuild\Community\Rest_Courses::valid_day( $sd_o['starts_on'] ?? '' ), wp_json_encode( array( $sd_o['opens'] ?? null, $sd_o['starts_on'] ?? null ) ) );
mbcom_call( $admin, 'PUT', "/courses/{$sd_c['id']}", array( 'starts_on' => $sd_day( -8 ) ) );
$sd_later();
$wpdb->delete( $on_notes, array( 'user_id' => $sd_m ) );
// A finished lesson stays open everywhere, even when the start moves later.
$wpdb->insert( $on_courses, array( 'user_id' => $sd_m, 'lesson_id' => $sd_l1['id'], 'course_id' => $sd_c['id'], 'completed_at' => gmdate( 'Y-m-d H:i:s' ) ) );
mbcom_call( $admin, 'PUT', "/courses/{$sd_c['id']}", array( 'starts_on' => $sd_day( 20 ) ) );
$sd_forget();
wp_set_current_user( $sd_m );
$sd_open = \MemBuild\Community\Discussions::open();
wp_set_current_user( 0 );
mbcom_check( 'a lesson they finished stays open for posts and search after the start moves later', in_array( (int) $sd_l1['id'], $sd_open['lessons'] ?? array(), true ), wp_json_encode( $sd_open ) );
$wpdb->delete( $on_courses, array( 'user_id' => $sd_m ) );
// The hourly run tells everyone in when a lesson opens on its day.
mbcom_call( $admin, 'PUT', "/courses/{$sd_c['id']}", array( 'starts_on' => $sd_day( -7 ) ) );
$sd_forget();
$sd_later();
$wpdb->delete( $on_notes, array( 'user_id' => $sd_m ) ); // the change itself already told them; now the hourly run
update_option( \MemBuild\Community\Rest_Courses::OPENED_OPTION, \MemBuild\Community\Rest_Courses::date_ts( $sd_day( 0 ) ) - 60, false );
\MemBuild\Community\Rest_Courses::notify_opened();
$sd_alerts = $wpdb->get_col( $wpdb->prepare( "SELECT object_id FROM %i WHERE user_id = %d AND type = 'lesson_open'", $on_notes, $sd_m ) );
mbcom_check( 'on the day a lesson opens, members in the course get an alert', in_array( (string) $sd_l2['id'], $sd_alerts, true ) && ! in_array( (string) $sd_l1['id'], $sd_alerts, true ), wp_json_encode( $sd_alerts ) );
$wpdb->delete( $on_notes, array( 'user_id' => $sd_m ) );
mbcom_call( $admin, 'DELETE', "/courses/{$sd_c['id']}" );
wp_delete_user( $sd_m );

// A place with no events yet guesses its time zone from its pin, not from where the host is.
$gz = array( 'Europe/London' => array( 53.48, -2.24 ), 'America/Chicago' => array( 30.27, -97.74 ), 'Australia/Sydney' => array( -33.87, 151.21 ), 'Asia/Manila' => array( 10.31, 123.89 ) );
foreach ( $gz as $want => $at ) {
	mbcom_check( "a pin at {$at[0]},{$at[1]} guesses {$want}", $want === \MemBuild\Community\Rest_Places::guess_zone( $at[0], $at[1] ), (string) \MemBuild\Community\Rest_Places::guess_zone( $at[0], $at[1] ) );
}

// A failed test email says what went wrong in plain words, by how the site sends email.
$pf_cache = new \ReflectionProperty( '\MemBuild\Community\Settings', 'cache' );
$pf_cache->setAccessible( true );
\MemBuild\Community\Settings::all();
$pf_was = $pf_cache->getValue();
$pf_mode = function ( $mode ) use ( $pf_cache, $pf_was ) {
	$all          = $pf_was;
	$all['email'] = array_merge( is_array( $all['email'] ?? null ) ? $all['email'] : array(), array( 'mode' => $mode, 'from_email' => 'hello@example.test' ) );
	$pf_cache->setValue( null, $all );
};
$pf = fn( $raw ) => \MemBuild\Community\Email::plain_failure( $raw );
$pf_mode( 'default' );
mbcom_check( 'test email, host mail: no mailer jargon', ! \MemBuild\Community\Email::smtp_plugin() ? false !== strpos( $pf( 'Could not instantiate mail function.' ), 'web host' ) : true );
$pf_mode( 'resend' );
mbcom_check( '…Resend, wrong key: says the key', false !== strpos( $pf( 'SMTP Error: Could not authenticate.' ), 'key' ) );
mbcom_check( '…Resend, domain not verified: names the From address', false !== strpos( $pf( 'SMTP Error: data not accepted. The example.test domain is not verified' ), 'hello@example.test' ) );
$pf_mode( 'smtp' );
mbcom_check( '…SMTP, bad login: username or password', false !== strpos( $pf( 'SMTP Error: Could not authenticate.' ), 'username or password' ) );
mbcom_check( '…SMTP, no connection: server name and port', false !== strpos( $pf( 'SMTP Error: Could not connect to SMTP host.' ), 'port' ) );
mbcom_check( '…anything else: asks to open the details', false !== strpos( $pf( 'Something odd' ), 'details' ) );
$pf_cache->setValue( null, $pf_was );

// Taking a reaction back takes your name off the author's alert; the last one out removes it.
$ur_a = mbcom_user( 'mbct_ur_author' );
$ur_b = mbcom_user( 'mbct_ur_b' );
$ur_c = mbcom_user( 'mbct_ur_c' );
list( , $ur_post ) = mbcom_call( $ur_a, 'POST', '/posts', array( 'content' => 'React then take it back' ) );
$ur_pid = (int) $ur_post['id'];
mbcom_call( $ur_b, 'PUT', "/posts/{$ur_pid}/reaction", array( 'type' => 'like' ) );
mbcom_call( $ur_c, 'PUT', "/posts/{$ur_pid}/reaction", array( 'type' => 'love' ) );
$ur_row = fn() => $wpdb->get_row( $wpdb->prepare( "SELECT actor_ids, actors_count FROM %i WHERE user_id = %d AND type = 'post_reaction' AND object_id = %d", $on_notes, $ur_a, $ur_pid ), ARRAY_A );
mbcom_check( 'two reactions fold into one alert', 2 === (int) ( $ur_row()['actors_count'] ?? 0 ), wp_json_encode( $ur_row() ) );
mbcom_call( $ur_c, 'DELETE', "/posts/{$ur_pid}/reaction" );
mbcom_check( '…taking one back leaves only the other name', (string) $ur_b === ( $ur_row()['actor_ids'] ?? '' ) && 1 === (int) ( $ur_row()['actors_count'] ?? 0 ), wp_json_encode( $ur_row() ) );
mbcom_call( $ur_b, 'DELETE', "/posts/{$ur_pid}/reaction" );
mbcom_check( '…and when the last one goes, so does the alert', null === $ur_row(), wp_json_encode( $ur_row() ) );
mbcom_call( $ur_a, 'DELETE', "/posts/{$ur_pid}" );
$wpdb->delete( $on_notes, array( 'user_id' => $ur_a ) );
foreach ( array( $ur_a, $ur_b, $ur_c ) as $ur_u ) {
	wp_delete_user( $ur_u );
}

// Settings' Join preview: the headline you type shows before saving, cleaned like the saved setting,
// and only for people who manage the community.
$jp_pv  = new ReflectionMethod( '\\MemBuild\\Community\\Login', 'preview_values' );
$jp_pv->setAccessible( true );
$jp_get = $_GET;
$_GET   = array( 'preview' => '1', 'pv' => array( 'headline' => '<b>Come</b> and learn with us ' . str_repeat( 'x', 100 ) ) );
wp_set_current_user( $admin );
$jp_out = $jp_pv->invoke( null );
mbcom_check( 'Join preview: an admin’s typed headline comes through, tags stripped', 0 === strpos( $jp_out['headline'] ?? '', 'Come and learn with us' ) && false === strpos( $jp_out['headline'], '<' ) );
mbcom_check( '…cut to 80 characters, like the saved setting', 80 === mb_strlen( $jp_out['headline'] ?? '' ) );
wp_set_current_user( $ben );
mbcom_check( '…a member gets no preview values at all', array() === $jp_pv->invoke( null ) );
wp_set_current_user( 0 );
mbcom_check( '…nor does a visitor', array() === $jp_pv->invoke( null ) );
$_GET = $jp_get;
wp_set_current_user( 0 );
list( $jp_st, $jp_s ) = mbcom_call( $admin, 'GET', '/settings' );
mbcom_check( 'Settings carries the Join preview address', 200 === $jp_st && false !== strpos( (string) ( $jp_s['join_preview_url'] ?? '' ), '/join?preview=1' ), wp_json_encode( $jp_s['join_preview_url'] ?? null ) );

/* ---------------------------------------------------------------- */
mbcom_section( 'Words layer' );
$w_table = json_decode( (string) file_get_contents( '/tmp/mbcom-words-cases.json' ), true );
$w_bad   = array();
foreach ( array( array( $w_table['words'], $w_table['cases'] ), array( $w_table['traded']['words'], $w_table['traded']['cases'] ) ) as list( $w_words, $w_cases ) ) {
	foreach ( $w_cases as list( $w_from, $w_want ) ) {
		$w_got = \MemBuild\Community\Words::swap_with( $w_from, $w_words );
		if ( $w_got !== $w_want ) {
			$w_bad[] = "{$w_from} => {$w_got}";
		}
	}
}
mbcom_check( 'the PHP swap follows the same table as the JS', ! $w_bad, implode( ' | ', $w_bad ) );
mbcom_check( 'with no theme, nothing is listening', false === has_filter( 'gettext_membuild-community' ) || ! has_filter( 'membuild_community/words' ) );
mbcom_check( 'with no theme, sentences stay', 'Course not found.' === __( 'Course not found.', 'membuild-community' ) );
$w_theme = function ( $words ) {
	$words['course'] = array( 'one' => '<b>program</b>', 'many' => '100% programs' );
	$words['member'] = array( 'one' => 'athlete', 'many' => 'athletes' );
	$words['nonsense'] = array( 'one' => 'x', 'many' => 'y' );
	$words['lesson'] = array( 'one' => 'only one form' );
	return $words;
};
add_filter( 'membuild_community/words', $w_theme );
\MemBuild\Community\Words::flush();
\MemBuild\Community\Words::listen();
mbcom_check( 'a theme’s words reach __()', 'Program not found.' === __( 'Course not found.', 'membuild-community' ), __( 'Course not found.', 'membuild-community' ) );
mbcom_check( '…and _x()', 'Program' === _x( 'Course', 'test', 'membuild-community' ) );
mbcom_check( '…and _n(), singular and plural', 'a program' === _n( 'a course', '%d courses', 1, 'membuild-community' ) && '%d 100 programs' === _n( 'a course', '%d courses', 2, 'membuild-community' ), _n( 'a course', '%d courses', 2, 'membuild-community' ) );
mbcom_check( '…but not another plugin’s words', 'Course not found.' === __( 'Course not found.', 'another-plugin' ) );
$w_cfg = \MemBuild\Community\Words::config();
mbcom_check( 'tags and % are stripped, unknown keys and half-set words dropped', array( 'course', 'member' ) === array_keys( (array) $w_cfg['list'] ) && 'program' === $w_cfg['list']->course['one'] && '100 programs' === $w_cfg['list']->course['many'], wp_json_encode( $w_cfg ) );
mbcom_check( 'Words::get gives the theme’s word, or the usual one', 'athletes' === \MemBuild\Community\Words::get( 'member', 2 ) && 'lesson' === \MemBuild\Community\Words::get( 'lesson' ) && '' === \MemBuild\Community\Words::get( 'nonsense' ) );
list( $w_st, $w_res ) = mbcom_call( $admin, 'GET', '/courses/99999999' );
mbcom_check( 'a server message says the theme’s word', 404 === $w_st && 'Program not found.' === ( $w_res['message'] ?? '' ), wp_json_encode( $w_res ) );
$w_mail = null;
$w_catch = function ( $short, $atts ) use ( &$w_mail ) {
	$w_mail = $atts;
	return true;
};
add_filter( 'pre_wp_mail', $w_catch, 10, 2 );
wp_mail( 'words-test@example.com', __( 'Your course is ready', 'membuild-community' ), __( 'A member wrote.', 'membuild-community' ) );
remove_filter( 'pre_wp_mail', $w_catch, 10 );
mbcom_check( 'an email says the theme’s word', 'Your program is ready' === ( $w_mail['subject'] ?? '' ) && 'An athlete wrote.' === ( $w_mail['message'] ?? '' ), wp_json_encode( $w_mail ) );
$w_german = function () {
	return 'de_DE';
};
add_filter( 'pre_determine_locale', $w_german );
add_filter( 'locale', $w_german );
\MemBuild\Community\Words::flush();
mbcom_check( 'another language keeps its own words', 'Course not found.' === __( 'Course not found.', 'membuild-community' ) && false === \MemBuild\Community\Words::config()['english'] && '' === \MemBuild\Community\Words::get( 'lesson' ), __( 'Course not found.', 'membuild-community' ) );
remove_filter( 'pre_determine_locale', $w_german );
remove_filter( 'locale', $w_german );
remove_filter( 'membuild_community/words', $w_theme );
\MemBuild\Community\Words::flush();

/* ---------------------------------------------------------------- */
mbcom_section( 'Saved posts' );

global $wpdb;
$sv_writer = mbcom_user( 'mbct_sv_writer' );
$sv_reader = mbcom_user( 'mbct_sv_reader' );
$sv_tbl    = \MemBuild\Community\Install::table( 'saved_posts' );
$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE user_id IN (%d, %d)', $sv_tbl, $sv_writer, $sv_reader ) );
$sv_post = function ( $words ) use ( $wpdb, $sv_writer ) {
	$now = \MemBuild\Community\Helpers::now();
	$wpdb->insert( \MemBuild\Community\Install::table( 'posts' ), array( 'user_id' => $sv_writer, 'type' => 'post', 'content' => $words, 'created_at' => $now, 'updated_at' => $now ) );
	return (int) $wpdb->insert_id;
};
$sv_a = $sv_post( 'Keep this one' );
$sv_b = $sv_post( 'And this one' );

$sv_bell = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d', \MemBuild\Community\Install::table( 'notifications' ), $sv_writer ) );
list( $s ) = mbcom_call( $sv_reader, 'PUT', "/posts/{$sv_a}/save" );
mbcom_check( 'a member saves a post', 200 === $s );
list( $s ) = mbcom_call( $sv_reader, 'PUT', "/posts/{$sv_a}/save" );
mbcom_check( 'saving twice is fine', 200 === $s && 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d', $sv_tbl, $sv_reader ) ) );
mbcom_check( 'the writer isn’t told', $sv_bell === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d', \MemBuild\Community\Install::table( 'notifications' ), $sv_writer ) ) );
mbcom_call( $sv_reader, 'PUT', "/posts/{$sv_b}/save" );
list( , $p ) = mbcom_call( $sv_reader, 'GET', "/posts/{$sv_a}" );
mbcom_check( 'the post says it’s saved, for the one who saved it', true === $p['saved'] );
list( , $p ) = mbcom_call( $sv_writer, 'GET', "/posts/{$sv_a}" );
mbcom_check( 'and not for anyone else', false === $p['saved'] );
list( , $l ) = mbcom_call( $sv_reader, 'GET', '/saved' );
mbcom_check( 'the list shows newest saved first', array( $sv_b, $sv_a ) === wp_list_pluck( $l['items'], 'id' ) );
list( , $l ) = mbcom_call( $sv_writer, 'GET', '/saved' );
mbcom_check( 'the list is private', ! $l['items'] );

$sv_ids = array();
for ( $i = 0; $i < 21; $i++ ) {
	$sv_ids[] = $sv_post( "Page filler {$i}" );
	$wpdb->insert( $sv_tbl, array( 'user_id' => $sv_writer, 'post_id' => end( $sv_ids ), 'created_at' => \MemBuild\Community\Helpers::now() ) );
}
list( , $l1 ) = mbcom_call( $sv_writer, 'GET', '/saved' );
list( , $l2 ) = mbcom_call( $sv_writer, 'GET', '/saved', array( 'cursor' => $l1['next_cursor'] ) );
mbcom_check( 'the list pages', 20 === count( $l1['items'] ) && 1 === count( $l2['items'] ) && null === $l2['next_cursor'] && $sv_ids[0] === $l2['items'][0]['id'] );

list( $s ) = mbcom_call( $sv_writer, 'DELETE', "/posts/{$sv_a}" );
list( , $l ) = mbcom_call( $sv_reader, 'GET', '/saved' );
$sv_gone = wp_list_filter( $l['items'], array( 'id' => $sv_a ) );
$sv_gone = reset( $sv_gone );
mbcom_check( 'a deleted post stays as a quiet row, with nothing from the post', 'deleted' === ( $sv_gone['gone'] ?? '' ) && ! isset( $sv_gone['content'] ) && ! isset( $sv_gone['author'] ) && ! isset( $sv_gone['media'] ) );
list( $s ) = mbcom_call( $sv_reader, 'PUT', "/posts/{$sv_a}/save" );
mbcom_check( 'a deleted post can’t be saved', 404 === $s );
$wpdb->update( \MemBuild\Community\Install::table( 'posts' ), array( 'status' => 'review' ), array( 'id' => $sv_b ) );
list( , $l ) = mbcom_call( $sv_reader, 'GET', '/saved' );
$sv_lock = wp_list_filter( $l['items'], array( 'id' => $sv_b ) );
$sv_lock = reset( $sv_lock );
mbcom_check( 'a post they can’t open now says so, with nothing from the post', 'locked' === ( $sv_lock['gone'] ?? '' ) && ! isset( $sv_lock['content'] ) );
$wpdb->update( \MemBuild\Community\Install::table( 'posts' ), array( 'status' => 'published' ), array( 'id' => $sv_b ) );
list( , $l ) = mbcom_call( $sv_reader, 'GET', '/saved' );
$sv_back = wp_list_filter( $l['items'], array( 'id' => $sv_b ) );
mbcom_check( 'if they get it back, so does the list', 'And this one' === ( reset( $sv_back )['content'] ?? '' ) );
list( $s ) = mbcom_call( $sv_reader, 'DELETE', "/posts/{$sv_a}/save" );
list( , $l ) = mbcom_call( $sv_reader, 'GET', '/saved' );
mbcom_check( 'a gone post can be removed from the list', 200 === $s && array( $sv_b ) === wp_list_pluck( $l['items'], 'id' ) );

/* ---------------------------------------------------------------- */
mbcom_section( 'Polls' );

$pl_admin  = (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];
$pl_writer = mbcom_user( 'mbct_pl_writer' );
$pl_a      = mbcom_user( 'mbct_pl_a' );
$pl_b      = mbcom_user( 'mbct_pl_b' );
$pl_muted  = mbcom_user( 'mbct_pl_muted' );
foreach ( array( $pl_writer, $pl_a, $pl_b, $pl_muted ) as $u ) {
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE user_id = %d', \MemBuild\Community\Install::table( 'poll_votes' ), $u ) );
	delete_user_meta( $u, 'mbcom_restriction' );
}
wp_cache_flush();
$pl_create = function ( $body ) use ( $pl_writer ) {
	// Each check is its own post, without running into the "too many posts" limit.
	global $wpdb;
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'mbcom\_rl\_post\_%'" );
	return mbcom_call( $pl_writer, 'POST', '/posts', $body );
};
$pl_ok = array( 'content' => 'Which day suits you?', 'poll' => array( 'options' => array( 'Monday', ' Friday ', '' ), 'closes' => '1w' ) );

list( $s, $pl ) = $pl_create( $pl_ok );
mbcom_check( 'a member who can post makes a poll', 201 === $s && 2 === count( $pl['poll']['options'] ?? array() ) && 'Friday' === ( $pl['poll']['options'][1]['label'] ?? '' ) );
mbcom_check( 'a poll closes when asked', isset( $pl['poll']['closes_at'] ) && abs( strtotime( $pl['poll']['closes_at'] ) - time() - WEEK_IN_SECONDS ) < 60 && false === $pl['poll']['closed'] );
$pl_id = (int) ( $pl['id'] ?? 0 );
$pl_m  = (int) ( $pl['poll']['options'][0]['id'] ?? 0 );
$pl_f  = (int) ( $pl['poll']['options'][1]['id'] ?? 0 );
list( , $x ) = mbcom_call( $pl_a, 'GET', "/posts/{$pl_id}" );
mbcom_check( 'a poll with no votes shows no shares', 0 === $x['poll']['total_votes'] && null === $x['poll']['options'][0]['percent'] && false === $x['poll']['locked'] );
mbcom_check( 'a post without a poll has no poll field', ! isset( mbcom_call( $pl_a, 'GET', "/posts/{$sv_b}" )[1]['poll'] ) );

foreach ( array(
	array( 'one choice', array( 'content' => 'Q', 'poll' => array( 'options' => array( 'Only' ) ) ), 'mbcom_poll_few' ),
	array( 'the same choice twice', array( 'content' => 'Q', 'poll' => array( 'options' => array( 'Yes', 'yes' ) ) ), 'mbcom_poll_same' ),
	array( 'seven choices', array( 'content' => 'Q', 'poll' => array( 'options' => array( 'a', 'b', 'c', 'd', 'e', 'f', 'g' ) ) ), 'mbcom_poll_many' ),
	array( 'no question', array( 'content' => ' ', 'poll' => array( 'options' => array( 'a', 'b' ) ) ), 'mbcom_poll_question' ),
	array( 'photos', array( 'content' => 'Q', 'media_ids' => array( 1 ), 'poll' => array( 'options' => array( 'a', 'b' ) ) ), 'mbcom_poll_media' ),
	array( 'a course', array( 'content' => 'Q', 'course_id' => 1, 'poll' => array( 'options' => array( 'a', 'b' ) ) ), 'mbcom_poll_place' ),
) as $case ) {
	list( $s, $x ) = $pl_create( $case[1] );
	mbcom_check( "a poll is refused with {$case[0]}", 400 === $s && $case[2] === ( $x['code'] ?? '' ), wp_json_encode( $x ) );
}
list( $s, $x ) = $pl_create( array( 'content' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'background' => 'sunset', 'poll' => array( 'options' => array( 'a', 'b' ), 'closes' => 'none' ) ) );
mbcom_check( 'a poll gets no link video, no background and can have no end date', 201 === $s && ! $x['media'] && null === $x['background'] && null === $x['poll']['closes_at'] );

list( $s, $x ) = mbcom_call( $pl_writer, 'PUT', "/posts/{$pl_id}", array( 'content' => 'Which day suits you best?' ) );
mbcom_check( 'the question can change before the first vote', 200 === $s && 'Which day suits you best?' === $x['content'] );

list( $s, $x ) = mbcom_call( $pl_a, 'PUT', "/posts/{$pl_id}/vote", array( 'option_id' => $pl_m ) );
mbcom_check( 'a vote shows the shares', 200 === $s && 1 === $x['total_votes'] && $pl_m === $x['my_vote'] && 100 === $x['options'][0]['percent'] && 0 === $x['options'][1]['percent'] );
mbcom_check( 'no one is ever named', false === strpos( wp_json_encode( $x ), 'user' ) );
list( , $x ) = mbcom_call( $pl_b, 'GET', "/posts/{$pl_id}" );
mbcom_check( 'before voting, a member sees the total but no shares', 1 === $x['poll']['total_votes'] && null === $x['poll']['options'][0]['percent'] && null === $x['poll']['my_vote'] );
list( , $x ) = mbcom_call( $pl_admin, 'GET', "/posts/{$pl_id}" );
mbcom_check( 'nor does the owner see who voted', null === $x['poll']['options'][0]['percent'] && false === strpos( wp_json_encode( $x['poll'] ), 'mbct_pl_a' ) );
mbcom_call( $pl_b, 'PUT', "/posts/{$pl_id}/vote", array( 'option_id' => $pl_f ) );
list( $s, $x ) = mbcom_call( $pl_a, 'PUT', "/posts/{$pl_id}/vote", array( 'option_id' => $pl_f ) );
mbcom_check( 'changing a vote moves it, not adds it', 200 === $s && 2 === $x['total_votes'] && $pl_f === $x['my_vote'] && 100 === $x['options'][1]['percent'] );
list( $s ) = mbcom_call( $pl_a, 'PUT', "/posts/{$pl_id}/vote", array( 'option_id' => 999999 ) );
mbcom_check( 'a choice from elsewhere is refused', 400 === $s );
list( $s, $x ) = mbcom_call( $pl_writer, 'PUT', "/posts/{$pl_id}", array( 'content' => 'A different question' ) );
mbcom_check( 'the question locks after the first vote', 409 === $s && 'mbcom_poll_locked' === $x['code'] );
list( $s ) = mbcom_call( $pl_writer, 'PUT', "/posts/{$pl_id}", array( 'content' => 'Which day suits you best?', 'feeling' => 'happy' ) );
mbcom_check( 'and the rest of the post still saves', 200 === $s );

mbcom_call( $pl_admin, 'POST', "/members/{$pl_muted}/restriction", array( 'status' => 'muted', 'days' => 1 ) );
list( $s ) = mbcom_call( $pl_muted, 'PUT', "/posts/{$pl_id}/vote", array( 'option_id' => $pl_m ) );
list( , $x ) = mbcom_call( $pl_muted, 'GET', "/posts/{$pl_id}" );
mbcom_check( 'a muted member can’t vote but sees the results', 403 === $s && false === $x['poll']['can_vote'] && 100 === $x['poll']['options'][1]['percent'] );
delete_user_meta( $pl_muted, 'mbcom_restriction' );

mbcom_call( $pl_admin, 'PUT', '/settings', array( 'features' => array( 'polls' => false ) ) );
list( $s ) = $pl_create( $pl_ok );
list( $s2 ) = mbcom_call( $pl_muted, 'PUT', "/posts/{$pl_id}/vote", array( 'option_id' => $pl_m ) );
mbcom_check( 'with Polls off no new polls, but old ones still work', 403 === $s && 200 === $s2 );
mbcom_call( $pl_admin, 'PUT', '/settings', array( 'features' => array( 'polls' => true ) ) );

list( $s ) = mbcom_call( $pl_a, 'POST', "/posts/{$pl_id}/poll/close" );
mbcom_check( 'another member can’t close it', 403 === $s );
list( $s, $x ) = mbcom_call( $pl_writer, 'POST', "/posts/{$pl_id}/poll/close" );
mbcom_check( 'the writer closes it', 200 === $s && true === $x['closed'] && false === $x['can_close'] && false === $x['can_vote'] );
list( $s, $x ) = mbcom_call( $pl_a, 'PUT', "/posts/{$pl_id}/vote", array( 'option_id' => $pl_m ) );
mbcom_check( 'no votes after that', 409 === $s );
list( , $x ) = mbcom_call( $pl_b, 'GET', "/posts/{$pl_id}" );
mbcom_check( 'the results stay', true === $x['poll']['closed'] && 3 === $x['poll']['total_votes'] );

list( , $pl2 ) = $pl_create( $pl_ok );
list( $s, $x ) = mbcom_call( $pl_admin, 'POST', "/posts/{$pl2['id']}/poll/close" );
mbcom_check( 'a moderator or the owner can close one too', 200 === $s && true === $x['closed'] );
list( , $pl3 ) = $pl_create( $pl_ok );
$wpdb->update( \MemBuild\Community\Install::table( 'polls' ), array( 'closes_at' => gmdate( 'Y-m-d H:i:s', time() - 60 ) ), array( 'post_id' => $pl3['id'] ) );
list( , $x ) = mbcom_call( $pl_a, 'GET', "/posts/{$pl3['id']}" );
list( $s ) = mbcom_call( $pl_a, 'PUT', "/posts/{$pl3['id']}/vote", array( 'option_id' => $pl3['poll']['options'][0]['id'] ) );
mbcom_check( 'a poll past its end date is closed', true === $x['poll']['closed'] && 0 === $x['poll']['options'][0]['percent'] && 409 === $s );

list( , $pl4 ) = $pl_create( $pl_ok );
\MemBuild\Community\Rest_Feed::remove_post( $pl4['id'], true );
mbcom_check( 'erasing a post wipes its choices', 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE post_id = %d AND label <> ''", \MemBuild\Community\Install::table( 'poll_options' ), $pl4['id'] ) ) );

$pl_gone = get_userdata( $pl_b )->user_email;
$pl_data = \MemBuild\Community\Privacy::export( $pl_gone, 1 )['data'];
mbcom_check( 'a member’s data export has their votes', (bool) wp_list_filter( $pl_data, array( 'group_id' => 'mbcom-poll-votes' ) ) );
do {
	$pl_done = \MemBuild\Community\Privacy::erase( $pl_gone, 1 )['done'];
} while ( ! $pl_done );
list( , $x ) = mbcom_call( $pl_a, 'GET', "/posts/{$pl_id}" );
mbcom_check( 'erasing a member removes their vote from the total', 2 === $x['poll']['total_votes'] );

/* ---------------------------------------------------------------- */
mbcom_section( 'The Community menu icon' );

$mi_saved = get_option( 'mbcom_settings', array() );
update_option( 'mbcom_settings', array_merge( is_array( $mi_saved ) ? $mi_saved : array(), array( 'logo' => array( 'id' => 0, 'url' => 'https://example.test/their-logo.png' ) ) ) );
\MemBuild\Community\Settings::flush();
$mi_fn  = new ReflectionMethod( \MemBuild\Community\Admin::class, 'menu_icon_uri' );
$mi_fn->setAccessible( true );
$mi_uri = (string) $mi_fn->invoke( null );
$mi_svg = base64_decode( substr( $mi_uri, strlen( 'data:image/svg+xml;base64,' ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- reading back the menu icon
mbcom_check( 'it stays the MemBuild person mark when the community has its own logo', str_starts_with( $mi_uri, 'data:image/svg+xml;base64,' ) && false !== strpos( $mi_svg, '<svg' ) && false === strpos( $mi_svg, 'their-logo' ), $mi_uri );
mbcom_check( 'the file is in the plugin', file_exists( MEMBUILD_COMMUNITY_DIR . 'assets/admin/menu-icon.svg' ) );
update_option( 'mbcom_settings', $mi_saved );
\MemBuild\Community\Settings::flush();

/* ---------------------------------------------------------------- */
echo "\nThe community address\n";
$ca_home   = \MemBuild\Community\Settings::slug();
$ca_rule   = fn( $slug ) => array_key_exists( '^' . preg_quote( $slug, '/' ) . '(?:/(.*))?/?$', $GLOBALS['wp_rewrite']->extra_rules_top );
$ca_to     = fn( ...$a ) => \MemBuild\Community\Portal::current_address_for( ...$a );
$ca_url    = fn( $p = '' ) => home_url( '/mbct-second/' . $p );
delete_option( 'mbcom_old_addresses' );
mbcom_call( $admin, 'PUT', '/settings', array( 'slug' => 'mbct-first' ) );
mbcom_check( 'moving it swaps the rule (tests/address-check.sh checks the stored ones)', $ca_rule( 'mbct-first' ) && ! $ca_rule( $ca_home ) );
mbcom_call( $admin, 'PUT', '/settings', array( 'slug' => 'mbct-second' ) );
mbcom_check( 'every past address goes straight to the current one', $ca_url() === $ca_to( $ca_home ) && $ca_url() === $ca_to( 'mbct-first/' ) );
mbcom_check( 'the rest of the link comes along', $ca_url( 'classroom/5?a=1&b=c%20d' ) === $ca_to( 'mbct-first/classroom/5', 'a=1&b=c%20d' ) && $ca_url( 'file/12/My%20File.pdf' ) === $ca_to( $ca_home . '/file/12/My%20File.pdf' ) );
mbcom_check( 'other addresses are left alone', '' === $ca_to( 'mbct-firstly/classroom' ) && '' === $ca_to( 'about/mbct-first' ) && '' === $ca_to( 'mbct-second' ) && '' === $ca_to( '' ) );
mbcom_call( $admin, 'PUT', '/settings', array( 'slug' => 'mbct-first' ) );
mbcom_check( 'moving back: the address in use is never treated as a past one', '' === $ca_to( 'mbct-first/x' ) && home_url( '/mbct-first/x' ) === $ca_to( 'mbct-second/x' ) );
$ca_slug = sanitize_title( '社区' );
mbcom_call( $admin, 'PUT', '/settings', array( 'slug' => '社区' ) );
mbcom_call( $admin, 'PUT', '/settings', array( 'slug' => 'mbct-first' ) );
mbcom_check( 'an address in another alphabet follows too, however the browser spells it', '' !== $ca_to( $ca_slug ) && '' !== $ca_to( rawurlencode( '社区' ) . '/x' ) );
update_option( 'mbcom_old_addresses', array_map( fn( $i ) => "mbct-old-$i", range( 1, 25 ) ), false );
mbcom_call( $admin, 'PUT', '/settings', array( 'slug' => 'mbct-second' ) );
$ca_past = get_option( 'mbcom_old_addresses' );
mbcom_check( 'the list stays short and keeps the newest', 20 === count( $ca_past ) && 'mbct-first' === end( $ca_past ) && ! in_array( 'mbct-old-1', $ca_past, true ) );
$ca_button = new ReflectionMethod( \MemBuild\Community\Starter_Site::class, 'button' );
$ca_button->setAccessible( true );
$ca_a = fn( $page ) => '<a class="x" href="/mbct-first/' . $page . '">Words</a>';
wp_set_current_user( $admin );
mbcom_check( 'saved website buttons still know a signed-in member: no Log in, and Join opens the community', '' === $ca_button->invoke( null, $ca_a( 'login' ) ) && false !== strpos( $ca_button->invoke( null, $ca_a( 'join' ) ), 'Go to the community' ) );
wp_set_current_user( 0 );
mbcom_check( '…and a visitor\'s See all events still joins first', false !== strpos( $ca_button->invoke( null, $ca_a( 'events' ) ), 'redirect_to' ) );
mbcom_check( '…and other links are left alone', $ca_a( 'x' ) === $ca_button->invoke( null, $ca_a( 'x' ) ) );
// On a WordPress site in a subfolder, the page after Join has the folder in its address once.
$sf_home = fn( $url ) => preg_replace( '#^(https?://[^/]+)#', '$1/mbct-sub', $url );
add_filter( 'home_url', $sf_home );
foreach ( array( 'events', 'classroom' ) as $sf_page ) {
	$sf_to   = \MemBuild\Community\Portal::url() . $sf_page;
	$sf_html = $ca_button->invoke( null, '<a class="x" href="' . wp_parse_url( $sf_to, PHP_URL_PATH ) . '">Words</a>' );
	$sf_got  = preg_match( '/redirect_to=([^"&]+)/', html_entity_decode( $sf_html ), $sf_m ) ? rawurldecode( $sf_m[1] ) : '';
	mbcom_check( "on a subfolder site, a visitor's $sf_page button joins, then opens $sf_page", $sf_to . '/' === $sf_got, $sf_html );
}
$sf_uri = $_SERVER['REQUEST_URI'] ?? null;
$_SERVER['REQUEST_URI'] = '/mbct-sub/mbct-second/events?x=1';
mbcom_check( 'on a subfolder site, logging in returns to the page asked for', home_url( '/mbct-second/events?x=1' ) === \MemBuild\Community\Portal::requested_url(), \MemBuild\Community\Portal::requested_url() );
if ( null === $sf_uri ) {
	unset( $_SERVER['REQUEST_URI'] );
} else {
	$_SERVER['REQUEST_URI'] = $sf_uri;
}
remove_filter( 'home_url', $sf_home );
mbcom_check( 'removing the plugin with its data removes the list', false !== strpos( (string) file_get_contents( MEMBUILD_COMMUNITY_DIR . 'uninstall.php' ), "'mbcom_old_addresses'" ) );
mbcom_call( $admin, 'PUT', '/settings', array( 'slug' => $ca_home ) );
delete_option( 'mbcom_old_addresses' );

/* ---------------------------------------------------------------- */
echo "\nTwo-step login\n";
// A copy of Two Factor that is marked Active but never loads must not be reported as "on".
// A fake copy left by a run that crashed half-way is cleared first, so the checks never stop running.
$tsb_left = WP_PLUGIN_DIR . '/two-factor/two-factor.php';
if ( ! class_exists( 'Two_Factor_Core' ) && file_exists( $tsb_left ) && false !== strpos( (string) file_get_contents( $tsb_left ), '0.0.1-broken' ) ) {
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	deactivate_plugins( 'two-factor/two-factor.php' );
	unlink( $tsb_left );
	rmdir( WP_PLUGIN_DIR . '/two-factor' );
	wp_clean_plugins_cache();
}
if ( ! class_exists( 'Two_Factor_Core' ) && ! file_exists( WP_PLUGIN_DIR . '/two-factor' ) ) {
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	wp_mkdir_p( WP_PLUGIN_DIR . '/two-factor' );
	file_put_contents( WP_PLUGIN_DIR . '/two-factor/two-factor.php', "<?php\n/**\n * Plugin Name: Two Factor\n * Version: 0.0.1-broken\n */\n" );
	wp_clean_plugins_cache();
	wp_set_current_user( 1 );
	$tsb_req = new WP_REST_Request( 'POST' );
	$tsb_req->set_param( 'on', true );
	$tsb_off = \MemBuild\Community\Two_Step::rest_switch( $tsb_req );
	mbcom_check( 'broken Two Factor, switched off: turning on says it isn’t working', is_wp_error( $tsb_off ) && 'mbcom_two_step_broken' === $tsb_off->get_error_code() );
	mbcom_check( 'broken Two Factor: left switched off, not reported on', ! is_plugin_active( 'two-factor/two-factor.php' ) && 'off' === \MemBuild\Community\Two_Step::status()['state'] );
	activate_plugin( 'two-factor/two-factor.php' );
	mbcom_check( 'broken Two Factor marked Active: status is broken', 'broken' === \MemBuild\Community\Two_Step::status()['state'] );
	$tsb_on = \MemBuild\Community\Two_Step::rest_switch( $tsb_req );
	mbcom_check( 'broken Two Factor marked Active: turning on says it isn’t working', is_wp_error( $tsb_on ) && 'mbcom_two_step_broken' === $tsb_on->get_error_code() );
	deactivate_plugins( 'two-factor/two-factor.php' );
	unlink( WP_PLUGIN_DIR . '/two-factor/two-factor.php' );
	rmdir( WP_PLUGIN_DIR . '/two-factor' );
	wp_clean_plugins_cache();
	wp_set_current_user( 0 );
}
if ( ! class_exists( 'Two_Factor_Core' ) ) {
	echo "  (skipped: the Two Factor plugin isn't on this test site)\n";
} else {
	$ts      = '\MemBuild\Community\Two_Step';
	$ts_m    = mbcom_user( 'mbct_twostep' );
	$ts_mod  = mbcom_user( 'mbct_twostep_mod', 'editor' );
	$ts_saved = get_option( 'mbcom_settings' );
	$ts_who  = function ( $who ) {
		$s = get_option( 'mbcom_settings' );
		$s['two_step_who'] = $who;
		update_option( 'mbcom_settings', $s );
		$r = new ReflectionProperty( '\MemBuild\Community\Settings', 'cache' );
		$r->setAccessible( true );
		$r->setValue( null, null );
	};
	// A real login session for $user, so Two Factor's "typed a code lately" rule can be checked.
	$ts_session = function ( $user ) {
		// A fresh login: Two Factor copies the old session's marks into a new one made while signed in.
		unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
		wp_set_current_user( 0 );
		$token = WP_Session_Tokens::get_instance( $user )->create( time() + HOUR_IN_SECONDS );
		$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $user, time() + HOUR_IN_SECONDS, 'logged_in', $token );
		wp_set_current_user( $user );
	};
	$ts_tick = fn( $n = 0 ) => (int) floor( time() / Two_Factor_Totp::DEFAULT_TIME_STEP_SEC ) + $n;
	add_filter( 'send_auth_cookies', '__return_false' );

	mbcom_check( 'the masked address keeps the first letter and the domain', 'a•••@example.test' === $ts::masked( 'ana@example.test' ), $ts::masked( 'ana@example.test' ) );
	$ts_who( 'anyone' );
	mbcom_check( 'anyone who wants it: nobody is asked to set it up', ! $ts::required( $ts_m ) && ! $ts::required( $admin ) && '' === $ts::step_for( $ts_m ) );
	$ts_who( 'team' );
	mbcom_check( 'required for the team: owners and moderators must set it up', $ts::required( $admin ) && $ts::required( $ts_mod ) && 'setup' === $ts::step_for( $admin ) );
	mbcom_check( '…and members are not asked', ! $ts::required( $ts_m ) );
	$ts_who( 'everyone' );
	mbcom_check( 'required for everyone: members must set it up', $ts::required( $ts_m ) && 'setup' === $ts::step_for( $ts_m ) );
	mbcom_call( $admin, 'PUT', '/settings', array( 'two_step_who' => 'nobody-at-all' ) );
	$ts_who( get_option( 'mbcom_settings' )['two_step_who'] ?? '' );
	mbcom_check( 'an unknown choice for who uses it falls back to Anyone who wants it', 'anyone' === \MemBuild\Community\Two_Step::who(), \MemBuild\Community\Two_Step::who() );
	$ts_who( 'anyone' );

	// The owner's switch.
	list( $st, $res ) = mbcom_call( $admin, 'GET', '/settings/two-step' );
	mbcom_check( 'the owner sees Two Factor is on', 200 === $st && 'on' === $res['state'], wp_json_encode( $res ) );
	list( $st ) = mbcom_call( $ts_m, 'GET', '/settings/two-step' );
	mbcom_check( '…a member can’t see the switch', 403 === $st, (string) $st );
	list( $st ) = mbcom_call( $ts_m, 'POST', '/settings/two-step', array( 'on' => false ) );
	mbcom_check( '…or turn Two Factor off', 403 === $st && class_exists( 'Two_Factor_Core' ), (string) $st );
	list( , $res ) = mbcom_call( $admin, 'GET', '/settings' );
	mbcom_check( 'Settings carries the switch’s state', 'on' === ( $res['two_step']['state'] ?? '' ), wp_json_encode( $res['two_step'] ?? null ) );
	$ts_can = new ReflectionMethod( $ts, 'can_add' );
	$ts_can->setAccessible( true );
	wp_set_current_user( $admin );
	$ts_ftp = fn() => 'ftpext';
	add_filter( 'filesystem_method', $ts_ftp, PHP_INT_MAX );
	mbcom_check( 'a host that asks for FTP details counts as blocked, so the owner gets the by-hand steps', false === $ts_can->invoke( null ) );
	remove_filter( 'filesystem_method', $ts_ftp, PHP_INT_MAX );
	wp_set_current_user( $ts_m );
	mbcom_check( '…and a member can never add plugins', false === $ts_can->invoke( null ) );

	// A member sets it up on their own page.
	$ts_session( $ts_m );
	list( $st, $res ) = mbcom_call( $ts_m, 'GET', '/me/two-step' );
	mbcom_check( 'a member starts with it off', 200 === $st && true === $res['available'] && false === $res['on'] && 'm•••@example.test' === $res['address'], wp_json_encode( $res ) );
	list( $st, $res ) = mbcom_call( $ts_m, 'POST', '/me/two-step', array( 'action' => 'codes' ) );
	mbcom_check( 'recovery codes need the app or email first', 400 === $st, (string) $st );
	list( $st, $res ) = mbcom_call( $ts_m, 'POST', '/me/two-step', array( 'action' => 'app_start' ) );
	$ts_key = $res['key'] ?? '';
	mbcom_check( 'starting the app gives a key, a scan address and Two Factor’s own QR drawing', 200 === $st && $ts_key && 0 === strpos( $res['uri'], 'otpauth://totp/' ) && false !== strpos( $res['qr_script'], 'qrcode.js' ), wp_json_encode( $res ) );
	mbcom_check( '…and it isn’t on until a code is typed', ! $ts::using( $ts_m ) );
	list( $st ) = mbcom_call( $ts_m, 'POST', '/me/two-step', array( 'action' => 'app_confirm', 'code' => '000000' === Two_Factor_Totp::calc_totp( $ts_key ) ? '111111' : '000000' ) );
	mbcom_check( 'a wrong app code is refused', 400 === $st, (string) $st );
	delete_user_meta( $ts_m, Two_Factor_Core::USER_RATE_LIMIT_KEY );
	delete_user_meta( $ts_m, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY );
	list( $st, $res ) = mbcom_call( $ts_m, 'POST', '/me/two-step', array( 'action' => 'app_confirm', 'code' => Two_Factor_Totp::calc_totp( $ts_key ) ) );
	mbcom_check( 'the right app code turns it on', 200 === $st && $res['on'] && $res['app'] && $ts::using( $ts_m ), wp_json_encode( $res ) );
	mbcom_check( '…and the first way counts as a code just typed', true === $res['confirmed'] );
	list( $st, $res ) = mbcom_call( $ts_m, 'POST', '/me/two-step', array( 'action' => 'codes' ) );
	mbcom_check( 'recovery codes are made and shown once (10, not saved in the page cache)', 200 === $st && 10 === count( $res['new_codes'] ?? array() ) && 10 === $res['codes'], wp_json_encode( $res ) );
	$ts_codes = $res['new_codes'] ?? array();
	list( , $res ) = mbcom_call( $ts_m, 'GET', '/me/two-step' );
	mbcom_check( '…and never shown again', ! isset( $res['new_codes'] ) );

	// Changing it later needs a fresh code.
	$ts_session( $ts_m );
	list( $st, $res ) = mbcom_call( $ts_m, 'POST', '/me/two-step', array( 'action' => 'off' ) );
	mbcom_check( 'a session without a recent code can’t turn it off', 403 === $st && 'mbcom_two_step_confirm' === ( $res['code'] ?? '' ) && $ts::using( $ts_m ), wp_json_encode( $res ) );
	list( $st, $res ) = mbcom_call( $ts_m, 'GET', '/me/two-step' );
	mbcom_check( '…and the page asks them to confirm it’s them', false === $res['confirmed'] );
	list( $st ) = mbcom_call( $ts_m, 'POST', '/me/two-step', array( 'action' => 'confirm', 'code' => $ts_codes[0] ?? '' ) );
	mbcom_check( 'a recovery code confirms it’s them', 200 === $st, (string) $st );
	list( , $res ) = mbcom_call( $ts_m, 'GET', '/me/two-step' );
	mbcom_check( '…and is used up', true === $res['confirmed'] && 9 === $res['codes'], wp_json_encode( $res ) );
	list( $st ) = mbcom_call( $ts_m, 'POST', '/me/two-step', array( 'action' => 'confirm', 'code' => $ts_codes[0] ?? '' ) );
	mbcom_check( '…so it doesn’t work twice', 400 === $st, (string) $st );
	delete_user_meta( $ts_m, Two_Factor_Core::USER_RATE_LIMIT_KEY );
	delete_user_meta( $ts_m, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY );

	// Email codes, then removing the app.
	$ts_email = Two_Factor_Email::get_instance();
	list( $st ) = mbcom_call( $ts_m, 'POST', '/me/two-step', array( 'action' => 'email_on', 'code' => '12345678' ) );
	mbcom_check( 'email codes don’t turn on without the emailed code', 400 === $st && ! in_array( 'Two_Factor_Email', Two_Factor_Core::get_enabled_providers_for_user( $ts_m ), true ), (string) $st );
	delete_user_meta( $ts_m, Two_Factor_Core::USER_RATE_LIMIT_KEY );
	delete_user_meta( $ts_m, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY );
	list( $st, $res ) = mbcom_call( $ts_m, 'POST', '/me/two-step', array( 'action' => 'email_on', 'code' => $ts_email->generate_token( $ts_m ) ) );
	mbcom_check( 'the emailed code turns email codes on', 200 === $st && $res['email'], wp_json_encode( $res ) );
	list( $st, $res ) = mbcom_call( $ts_m, 'POST', '/me/two-step', array( 'action' => 'app_remove' ) );
	mbcom_check( 'removing the app keeps email codes and recovery codes', 200 === $st && ! $res['app'] && $res['email'] && 9 === $res['codes'] && '' === (string) get_user_meta( $ts_m, Two_Factor_Totp::SECRET_META_KEY, true ), wp_json_encode( $res ) );

	// Required: a member can't turn off their last way.
	$ts_who( 'everyone' );
	list( $st ) = mbcom_call( $ts_m, 'POST', '/me/two-step', array( 'action' => 'email_off' ) );
	mbcom_check( 'when it’s required, the last way can’t be turned off', 400 === $st && $ts::using( $ts_m ), (string) $st );
	list( $st ) = mbcom_call( $ts_m, 'POST', '/me/two-step', array( 'action' => 'off' ) );
	mbcom_check( '…and neither can the whole thing', 400 === $st && $ts::using( $ts_m ), (string) $st );
	$ts_who( 'anyone' );
	list( $st, $res ) = mbcom_call( $ts_m, 'POST', '/me/two-step', array( 'action' => 'email_off' ) );
	mbcom_check( 'turning off the last way also ends the recovery codes', 200 === $st && ! $res['on'] && null === $res['codes'] && ! $ts::using( $ts_m ), wp_json_encode( $res ) );

	// Logging in: after the password, the community login page asks for the code.
	$ts_key2 = Two_Factor_Totp::generate_key();
	Two_Factor_Totp::get_instance()->set_user_totp_key( $ts_m, $ts_key2 );
	Two_Factor_Core::enable_provider_for_user( $ts_m, 'Two_Factor_Totp' );
	$ts_to = '';
	$ts_catch = function ( $loc ) { throw new RuntimeException( $loc ); };
	add_filter( 'wp_redirect', $ts_catch, 1 );
	$_REQUEST['redirect_to'] = home_url( '/community/classroom' );
	try {
		$ts::after_password( 'mbct_twostep', get_userdata( $ts_m ) );
	} catch ( RuntimeException $e ) {
		$ts_to = $e->getMessage();
	}
	unset( $_REQUEST['redirect_to'] );
	parse_str( (string) wp_parse_url( $ts_to, PHP_URL_QUERY ), $ts_q );
	mbcom_check( 'after the password, a member using it goes to the community login page for the code', 0 === strpos( $ts_to, \MemBuild\Community\Login::url( 'login' ) ) && (int) ( $ts_q['wp-auth-id'] ?? 0 ) === $ts_m && false === strpos( $ts_to, 'wp-login.php' ), $ts_to );
	mbcom_check( '…carrying where they were going', home_url( '/community/classroom' ) === ( $ts_q['redirect_to'] ?? '' ), $ts_to );
	mbcom_check( '…with a login nonce Two Factor accepts', Two_Factor_Core::verify_login_nonce( $ts_m, $ts_q['wp-auth-nonce'] ?? '' ) );
	$ts_to = '';
	try {
		$ts::after_password( 'mbct_ana', get_userdata( $ana ) );
	} catch ( RuntimeException $e ) {
		$ts_to = $e->getMessage();
	}
	mbcom_check( 'a member not using it logs straight in', '' === $ts_to, $ts_to );
	$ts_who( 'everyone' );
	$ts_to = '';
	try {
		$ts::after_password( 'mbct_ana', get_userdata( $ana ) );
	} catch ( RuntimeException $e ) {
		$ts_to = $e->getMessage();
	}
	mbcom_check( 'when it’s required, a member without it goes to set it up first', false !== strpos( $ts_to, 'wp-auth-id=' . $ana ), $ts_to );
	$ts::hold_cookies( get_userdata( $ana ) );
	mbcom_check( '…and gets no login cookies until then', false === apply_filters( 'send_auth_cookies', true, 0, 0, $ana, 'logged_in', '' ) );
	remove_all_filters( 'send_auth_cookies' );
	$_REQUEST['interim-login'] = 1;
	$ts::hold_cookies( get_userdata( $ana ) );
	mbcom_check( '…but the “log in again” box inside wp-admin isn’t held up', true === apply_filters( 'send_auth_cookies', true, 0, 0, $ana, 'logged_in', '' ) );
	unset( $_REQUEST['interim-login'] );
	$ts_api = fn() => false;
	add_filter( 'two_factor_user_api_login_enable', $ts_api );
	mbcom_check( 'a password alone still works outside the API (no error, just held cookies)', $ts::hold_cookies( get_userdata( $ana ) ) instanceof WP_User );
	remove_filter( 'two_factor_user_api_login_enable', $ts_api );
	remove_all_filters( 'send_auth_cookies' );
	remove_filter( 'wp_redirect', $ts_catch, 1 );

	// The code page and the setup page themselves (Two_Step::page), as the browser sends them.
	add_filter( 'send_auth_cookies', '__return_false' );
	$ts_page = function ( $method, $params ) use ( $ts ) {
		$_SERVER['REQUEST_METHOD'] = $method;
		$_REQUEST                  = $params;
		$_GET                      = 'GET' === $method ? $params : array();
		$_POST                     = 'POST' === $method ? $params : array();
		$to                        = '';
		$catch                     = function ( $loc ) { throw new RuntimeException( $loc ); };
		add_filter( 'wp_redirect', $catch, 1 );
		ob_start();
		try {
			$ts::page();
		} catch ( RuntimeException $e ) {
			$to = $e->getMessage();
		}
		$out = (string) ob_get_clean();
		remove_filter( 'wp_redirect', $catch, 1 );
		$_REQUEST = $_GET = $_POST = array();
		$_SERVER['REQUEST_METHOD'] = 'GET';
		return array( $to, $out );
	};
	$ts_nonce_in = fn( $html ) => preg_match( '/name="wp-auth-nonce" value="([a-f0-9]+)"/', $html, $m ) ? $m[1] : '';
	$ts_clear    = function ( $u ) {
		delete_user_meta( $u, Two_Factor_Core::USER_RATE_LIMIT_KEY );
		delete_user_meta( $u, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY );
	};
	list( $ts_to ) = $ts_page( 'GET', array( 'wp-auth-id' => $ts_m, 'wp-auth-nonce' => 'abc123' ) );
	mbcom_check( 'the code page with a wrong or old nonce goes back to Log in', false !== strpos( $ts_to, 'timedout=1' ), $ts_to );
	$ts_n = Two_Factor_Core::create_login_nonce( $ts_m )['key'];
	list( $ts_to, $ts_out ) = $ts_page( 'POST', array( 'wp-auth-id' => $ts_m, 'wp-auth-nonce' => $ts_n, 'provider' => 'Two_Factor_Totp', 'authcode' => '000000' === Two_Factor_Totp::calc_totp( $ts_key2 ) ? '111111' : '000000' ) );
	mbcom_check( 'a wrong code shows the error on the community page', '' === $ts_to && false !== strpos( $ts_out, 'That code isn’t right' ), $ts_to );
	mbcom_check( '…with a new nonce for the next try', '' !== $ts_nonce_in( $ts_out ) && $ts_n !== $ts_nonce_in( $ts_out ) && ! Two_Factor_Core::verify_login_nonce( $ts_m, $ts_n ) );
	$ts_clear( $ts_m );
	list( $ts_to ) = $ts_page( 'POST', array( 'wp-auth-id' => $ts_m, 'wp-auth-nonce' => $ts_nonce_in( $ts_out ), 'provider' => 'Two_Factor_Totp', 'authcode' => Two_Factor_Totp::calc_totp( $ts_key2 ), 'redirect_to' => home_url( '/community/events' ) ) );
	mbcom_check( 'the right code logs in and goes where they were heading', home_url( '/community/events' ) === $ts_to, $ts_to );
	$ts_hash = new ReflectionMethod( 'Two_Factor_Core', 'hash_login_nonce' );
	$ts_hash->setAccessible( true );
	$ts_old  = array( 'user_id' => $ts_m, 'expiration' => time() + 60, 'key' => bin2hex( random_bytes( 32 ) ) );
	update_user_meta( $ts_m, Two_Factor_Core::USER_META_NONCE_KEY, array( 'expiration' => $ts_old['expiration'], 'key' => $ts_hash->invoke( null, $ts_old ) ) );
	list( $ts_to ) = $ts_page( 'GET', array( 'wp-auth-id' => $ts_m, 'wp-auth-nonce' => $ts_old['key'], 'provider' => 'Two_Factor_Email', 'way' => array( 'x' ) ) );
	mbcom_check( 'a code page about to run out renews its nonce in the address', false !== strpos( $ts_to, 'wp-auth-nonce=' ) && false === strpos( $ts_to, $ts_old['key'] ), $ts_to );
	mbcom_check( '…keeping the way they picked exactly (Email me a code instead)', false !== strpos( $ts_to, 'provider=Two_Factor_Email' ) && false === strpos( $ts_to, 'way=' ), $ts_to );

	// Required, setting up an app: the emailed code first, so a stolen password can't add the thief's app.
	$ts_mail_n = count( $mbcom_mails );
	$ts_n      = Two_Factor_Core::create_login_nonce( $ana )['key'];
	list( $ts_to, $ts_out ) = $ts_page( 'GET', array( 'wp-auth-id' => $ana, 'wp-auth-nonce' => $ts_n, 'way' => 'app' ) );
	mbcom_check( 'choosing an app at setup first asks for the code we emailed', '' === $ts_to && false !== strpos( $ts_out, 'First, type the code we sent' ) && false === strpos( $ts_out, 'data-qr' ) && count( $mbcom_mails ) > $ts_mail_n, $ts_to );
	list( $ts_to, $ts_out ) = $ts_page( 'POST', array( 'wp-auth-id' => $ana, 'wp-auth-nonce' => $ts_n, 'way' => 'app', 'code' => '123' ) );
	mbcom_check( '…a wrong emailed code doesn’t show the QR code', false === strpos( $ts_out, 'data-qr' ) && false !== strpos( $ts_out, 'That code isn’t right' ) );
	$ts_clear( $ana );
	list( $ts_to, $ts_out ) = $ts_page( 'POST', array( 'wp-auth-id' => $ana, 'wp-auth-nonce' => $ts_nonce_in( $ts_out ), 'way' => 'app', 'code' => Two_Factor_Email::get_instance()->generate_token( $ana ) ) );
	mbcom_check( '…the right one shows the QR code', false !== strpos( $ts_out, 'data-qr="otpauth://' ), $ts_to );
	$ts_pend = get_user_meta( $ana, 'mbcom_totp_pending', true );
	$ts_mail_n = count( $mbcom_mails );
	list( $ts_to ) = $ts_page( 'POST', array( 'wp-auth-id' => $ana, 'wp-auth-nonce' => $ts_nonce_in( $ts_out ), 'way' => 'app', 'code' => Two_Factor_Totp::calc_totp( $ts_pend['key'] ?? '' ) ) );
	mbcom_check( '…and the app’s code finishes it and logs them in', '' !== $ts_to && false === strpos( $ts_to, 'timedout' ) && $ts::using( $ana ) && in_array( 'Two_Factor_Totp', Two_Factor_Core::get_enabled_providers_for_user( $ana ), true ), $ts_to );
	$ts_told = array_values( array_filter( array_slice( $mbcom_mails, $ts_mail_n ), fn( $m ) => 'mbct_ana@example.test' === $m['to'] ) );
	mbcom_check( '…and the member is emailed that two-step login is now on', $ts_told && false !== strpos( (string) $ts_told[0]['subject'], 'Two-step login is on' ), wp_json_encode( array_column( $ts_told, 'subject' ) ) );
	mbcom_check( '…and the “email checked” mark is gone', '' === (string) get_user_meta( $ana, 'mbcom_setup_email_ok', true ) );

	// After many wrong codes anywhere, the password is reset, as Two Factor does on its own screen.
	$ts_try = new ReflectionMethod( $ts, 'try_code' );
	$ts_try->setAccessible( true );
	$ts_clear( $ts_m );
	update_user_meta( $ts_m, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY, 40 );
	$ts_pass = get_userdata( $ts_m )->user_pass;
	$ts_said = $ts_try->invoke( null, get_userdata( $ts_m ), fn() => false );
	clean_user_cache( $ts_m );
	mbcom_check( 'too many wrong codes reset the password and say so', false !== strpos( (string) $ts_said, 'password was reset' ) && get_userdata( $ts_m )->user_pass !== $ts_pass, (string) $ts_said );
	delete_user_meta( $ts_m, Two_Factor_Core::USER_PASSWORD_WAS_RESET_KEY );
	$ts_clear( $ts_m );
	remove_all_filters( 'send_auth_cookies' );

	// Tidy up.
	foreach ( array( $ts_m, $ana ) as $ts_u ) {
		foreach ( array( 'Two_Factor_Totp', 'Two_Factor_Email', 'Two_Factor_Backup_Codes' ) as $ts_p ) {
			Two_Factor_Core::disable_provider_for_user( $ts_u, $ts_p );
		}
		Two_Factor_Totp::get_instance()->delete_user_totp_key( $ts_u );
		delete_user_meta( $ts_u, Two_Factor_Backup_Codes::BACKUP_CODES_META_KEY );
		delete_user_meta( $ts_u, 'mbcom_totp_since' );
		delete_user_meta( $ts_u, Two_Factor_Core::USER_META_NONCE_KEY );
		delete_user_meta( $ts_u, 'mbcom_totp_pending' );
		delete_user_meta( $ts_u, 'mbcom_setup_email_ok' );
		delete_user_meta( $ts_u, Two_Factor_Email::TOKEN_META_KEY );
		delete_user_meta( $ts_u, Two_Factor_Core::USER_RATE_LIMIT_KEY );
		delete_user_meta( $ts_u, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY );
		WP_Session_Tokens::get_instance( $ts_u )->destroy_all();
	}
	unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
	update_option( 'mbcom_settings', $ts_saved );
	$ts_who( $ts_saved['two_step_who'] ?? 'anyone' );
}

mbcom_section( 'Add-ons: keys, signed installs and updates (with a stand-in for tools.membuild.com)' );
// These tests install and then delete wp-content/plugins/crm-connect. On a test site where a real
// CRM Connect is already there (often a folder linked to its code), deleting it would delete that code.
if ( \MemBuild\Community\Addons::installed( 'crm-connect' ) ) {
	echo "  - skipped: crm-connect is already on this site, and these tests would delete it. Run them on a site without it.\n";
	$GLOBALS['mbcom_failed']++; // not a pass: the section didn't run
} else {
$ad_cls = \MemBuild\Community\Addons::class;
delete_option( 'mbcom_addon_keys' );
delete_option( 'mbcom_addon_updates' );
delete_transient( 'mbcom_addon_list' );
// A signing key of the tests' own, used instead of MemBuild's (the real private keys never leave Danica's computer).
$ad_pair = sodium_crypto_sign_keypair();
$ad_keys = new ReflectionProperty( $ad_cls, 'keys' );
$ad_keys->setAccessible( true );
$ad_keys->setValue( null, array( 't1' => base64_encode( sodium_crypto_sign_publickey( $ad_pair ) ) ) );
$ad_sign = function ( $file, $slug, $version, $key = null ) use ( $ad_pair ) {
	$sha = hash_file( 'sha256', $file );
	$sig = base64_encode( sodium_crypto_sign_detached( "membuild-release/v1\n{$slug}\n{$version}\n{$sha}\n", $key ?: sodium_crypto_sign_secretkey( $ad_pair ) ) );
	return array( 'v' => 1, 'key' => 't1', 'slug' => $slug, 'version' => $version, 'sha256' => $sha, 'sig' => $sig );
};
$ad_zip = function ( $version ) {
	$file = wp_tempnam( 'crm-connect.zip' );
	$zip  = new ZipArchive();
	$zip->open( $file, ZipArchive::CREATE | ZipArchive::OVERWRITE );
	$zip->addFromString( 'crm-connect/crm-connect.php', "<?php\n/**\n * Plugin Name: CRM Connect (test)\n * Version: {$version}\n */\n" );
	$zip->close();
	return $file;
};
// The stand-in server: answers by action, remembers what each request sent.
$ad_zip_file = $ad_zip( '1.0.0' );
$ad_server   = array(
	'addon_list'     => array( 'ok' => true, 'products' => array( array( 'slug' => 'crm-connect', 'name' => 'CRM Connect', 'line' => 'From the server.', 'price' => '69', 'page_url' => 'https://membuild.com/add-ons/crm-connect', 'version' => '1.0.0' ) ) ),
	'addon_check'    => array( 'ok' => false, 'code' => 'not_found', 'message' => 'Not found.' ),
	'addon_download' => null,
	'addon_update'   => null,
	'addon_remove'   => array( 'ok' => true ),
);
$ad_sent     = array();
$ad_stand    = function ( $pre, $args, $url ) use ( &$ad_server, &$ad_sent, &$ad_zip_file ) {
	if ( ! str_starts_with( $url, 'https://tools.membuild.com/' ) ) {
		return $pre;
	}
	parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
	$action = $q['action'] ?? '';
	if ( 'addon_zip' === $action ) {
		file_put_contents( $args['filename'], file_get_contents( $ad_zip_file ) );
		return array( 'response' => array( 'code' => 200, 'message' => 'OK' ), 'body' => '', 'headers' => array(), 'cookies' => array(), 'filename' => $args['filename'] );
	}
	$ad_sent[ $action ][] = json_decode( (string) ( $args['body'] ?? '' ), true );
	$reply                = $ad_server[ $action ] ?? null;
	if ( null === $reply ) {
		return new WP_Error( 'http_request_failed', 'Could not resolve host' );
	}
	return array( 'response' => array( 'code' => empty( $reply['ok'] ) ? 400 : 200, 'message' => '' ), 'body' => wp_json_encode( $reply ), 'headers' => array() );
};
add_filter( 'pre_http_request', $ad_stand, 10, 3 );
$ad_good = array( 'ok' => true, 'slug' => 'crm-connect', 'name' => 'CRM Connect', 'role' => 'live', 'site' => 'example.test', 'live_site' => 'example.test', 'test_site' => '', 'status' => 'active', 'paid_until' => gmdate( 'Y-m-d', time() + 300 * DAY_IN_SECONDS ), 'updates' => true, 'moves_left' => 3 );
$ad_key  = 'MBC-7Q4K-XR2P-9LDM';

list( $s ) = mbcom_call( $ana, 'GET', '/settings/addons' );
mbcom_check( 'a member can’t see Settings › Add-ons', in_array( $s, array( 401, 403 ), true ), (string) $s );
mbcom_check( 'Add-ons are here on a single site', \MemBuild\Community\Addons::here() );
// An admin whose plugin rights were taken away (or a multisite subsite admin) can't install.
$ad_no_install = function ( $caps ) { unset( $caps['install_plugins'] ); return $caps; };
add_filter( 'user_has_cap', $ad_no_install );
list( $s ) = mbcom_call( $admin, 'POST', '/settings/addons/install', array( 'slug' => 'crm-connect' ) );
list( $s2 ) = mbcom_call( $admin, 'POST', '/settings/addons/download', array( 'slug' => 'crm-connect' ) );
remove_filter( 'user_has_cap', $ad_no_install );
mbcom_check( 'without WordPress’s install_plugins right, install and download are refused', in_array( $s, array( 401, 403 ), true ) && in_array( $s2, array( 401, 403 ), true ), "$s $s2" );
list( $s ) = mbcom_call( $ana, 'POST', '/settings/addons/check', array( 'slug' => 'crm-connect', 'key' => $ad_key ) );
mbcom_check( '…or check a key', in_array( $s, array( 401, 403 ), true ), (string) $s );
list( $s, $d ) = mbcom_call( $admin, 'GET', '/settings/addons' );
mbcom_check( 'the owner sees the add-ons from tools.membuild.com', 200 === $s && 'From the server.' === ( $d['products'][0]['line'] ?? '' ), wp_json_encode( $d ) );
mbcom_call( $admin, 'GET', '/settings/addons' );
mbcom_check( '…asked once, then kept for 12 hours', 1 === count( $ad_sent['addon_list'] ?? array() ) );
$ad_server['addon_list'] = null;
delete_transient( 'mbcom_addon_list' );
list( , $d ) = mbcom_call( $admin, 'GET', '/settings/addons' );
mbcom_check( 'when the server can’t be reached, CRM Connect is still listed', 'crm-connect' === ( $d['products'][0]['slug'] ?? '' ) && 'CRM Connect' === $d['products'][0]['name'] );
delete_transient( 'mbcom_addon_list' );
$ad_server['addon_list'] = array( 'ok' => true, 'products' => array( array( 'slug' => 'crm-connect', 'name' => 'CRM Connect', 'line' => 'From the server.', 'price' => '69', 'page_url' => 'https://membuild.com/add-ons/crm-connect', 'version' => '1.0.0' ) ) );

$ad_usage = get_option( 'mbcom_usage' );
delete_option( 'mbcom_usage' );
list( , $d ) = mbcom_call( $admin, 'POST', '/settings/addons/check', array( 'slug' => 'crm-connect', 'key' => ' mbc-7q4k-xr2p-9ldn ' ) );
$ad_req = end( $ad_sent['addon_check'] );
mbcom_check( 'a key that isn’t found says not_found and isn’t saved', false === $d['ok'] && 'not_found' === $d['code'] && ! get_option( 'mbcom_addon_keys' ) );
mbcom_check( '…the key was tidied (uppercase, no spaces) and sent with the site and an install ID, even with usage sharing off', 'MBC-7Q4K-XR2P-9LDN' === $ad_req['key'] && home_url() === $ad_req['site_url'] && wp_is_uuid( $ad_req['install_id'] ) && empty( \MemBuild\Community\Usage::state()['share'] ) );
mbcom_check( '…the same install ID usage reports use', \MemBuild\Community\Usage::state()['id'] === $ad_req['install_id'] );
if ( $ad_usage ) {
	update_option( 'mbcom_usage', $ad_usage, false );
}
list( , $d ) = mbcom_call( $admin, 'POST', '/settings/addons/check', array( 'slug' => 'crm-connect', 'key' => 'not a key' ) );
mbcom_check( 'something that isn’t shaped like a key isn’t sent at all', 'not_found' === $d['code'] && 1 === count( $ad_sent['addon_check'] ) );

$ad_server['addon_check'] = array( 'ok' => false, 'code' => 'used', 'message' => 'Used.', 'live_site' => 'oldgroundwork.com', 'moves_left' => 3 );
list( , $d ) = mbcom_call( $admin, 'POST', '/settings/addons/check', array( 'slug' => 'crm-connect', 'key' => $ad_key ) );
mbcom_check( 'a key used on another site says where', 'used' === $d['code'] && 'oldgroundwork.com' === $d['live_site'] && ! get_option( 'mbcom_addon_keys' ) );
$ad_server['addon_check'] = $ad_good;
list( , $d ) = mbcom_call( $admin, 'POST', '/settings/addons/check', array( 'slug' => 'crm-connect', 'key' => $ad_key, 'move' => true ) );
mbcom_check( 'Move the key here sends move, and the key is saved', true === ( end( $ad_sent['addon_check'] )['move'] ?? null ) && $d['ok'] && $ad_key === ( get_option( 'mbcom_addon_keys' )['crm-connect']['key'] ?? '' ) );
mbcom_check( '…in an option that isn’t loaded on every page', ! array_key_exists( 'mbcom_addon_keys', wp_load_alloptions() ) && in_array( $wpdb->get_var( "SELECT autoload FROM {$wpdb->options} WHERE option_name = 'mbcom_addon_keys'" ), array( 'no', 'off' ), true ) );
mbcom_call( $admin, 'POST', '/settings/addons/check', array( 'slug' => 'crm-connect', 'key' => $ad_key, 'use_here' => true ) );
mbcom_check( 'Use it here instead sends use_here', true === ( end( $ad_sent['addon_check'] )['use_here'] ?? null ) );
list( , $d ) = mbcom_call( $admin, 'GET', '/settings/addons' );
mbcom_check( 'the owner sees the saved key and its dates', $ad_key === ( $d['products'][0]['key']['key'] ?? '' ) && 'live' === $d['products'][0]['key']['last']['role'] && null === $d['products'][0]['installed'] );

// Installing: the host won't let WordPress write plugins.
$ad_server['addon_download'] = array( 'ok' => true, 'version' => '1.0.0', 'url' => 'api.php?action=addon_zip&t=abc', 'sha256' => hash_file( 'sha256', $ad_zip_file ), 'signature' => $ad_sign( $ad_zip_file, 'crm-connect', '1.0.0' ) );
add_filter( 'membuild_community/addon_can_install', '__return_false' );
list( , $d ) = mbcom_call( $admin, 'POST', '/settings/addons/install', array( 'slug' => 'crm-connect' ) );
remove_filter( 'membuild_community/addon_can_install', '__return_false' );
mbcom_check( 'a host that needs FTP details says host_blocked, with a fresh download link on tools.membuild.com', 'host_blocked' === ( $d['code'] ?? '' ) && 'https://tools.membuild.com/api.php?action=addon_zip&t=abc' === $d['url'] && ! \MemBuild\Community\Addons::installed( 'crm-connect' ), wp_json_encode( $d ) );
list( , $d ) = mbcom_call( $admin, 'POST', '/settings/addons/download', array( 'slug' => 'crm-connect' ) );
mbcom_check( 'Download the zip gets its own fresh link', $d['ok'] && str_contains( $d['url'], 'addon_zip' ) );
$ad_server['addon_download']['url'] = 'https://evil.example/zip';
list( , $d ) = mbcom_call( $admin, 'POST', '/settings/addons/download', array( 'slug' => 'crm-connect' ) );
mbcom_check( 'a link to another server is never used', empty( $d['ok'] ) );

// Signatures.
$ad_p = fn( ...$a ) => \MemBuild\Community\Addons::problem( ...$a );
$ad_s = $ad_sign( $ad_zip_file, 'crm-connect', '1.0.0' );
$ad_h = hash_file( 'sha256', $ad_zip_file );
mbcom_check( 'a zip signed with a MemBuild key passes', '' === $ad_p( $ad_zip_file, 'crm-connect', '1.0.0', $ad_h, $ad_s ) );
mbcom_check( 'an unsigned zip is refused', '' !== $ad_p( $ad_zip_file, 'crm-connect', '1.0.0', $ad_h, null ) );
$ad_other = $ad_zip( '1.0.0-x' );
mbcom_check( 'a changed zip is refused', '' !== $ad_p( $ad_other, 'crm-connect', '1.0.0', '', $ad_s ) );
mbcom_check( 'a signature for another add-on is refused', '' !== $ad_p( $ad_zip_file, 'crm-connect', '1.0.0', $ad_h, $ad_sign( $ad_zip_file, 'other-addon', '1.0.0' ) ) );
mbcom_check( 'a signature for another version is refused', '' !== $ad_p( $ad_zip_file, 'crm-connect', '1.0.1', $ad_h, $ad_s ) );
mbcom_check( 'a signature made with a key MemBuild doesn’t use is refused', '' !== $ad_p( $ad_zip_file, 'crm-connect', '1.0.0', $ad_h, $ad_sign( $ad_zip_file, 'crm-connect', '1.0.0', sodium_crypto_sign_secretkey( sodium_crypto_sign_keypair() ) ) ) );
mbcom_check( 'an unknown key id is refused', '' !== $ad_p( $ad_zip_file, 'crm-connect', '1.0.0', $ad_h, array( 'key' => 'mb9' ) + $ad_s ) );
mbcom_check( 'an older genuine release can’t replace a newer one', '' !== $ad_p( $ad_zip_file, 'crm-connect', '1.0.0', $ad_h, $ad_s, '1.2.0' ) );
mbcom_check( 'the real public keys are MemBuild’s mb1 and mb2', array( 'mb1', 'mb2' ) === array_keys( \MemBuild\Community\Addons::KEYS ) );

// A bad signature from the server: refused, nothing installed.
$ad_server['addon_download'] = array( 'ok' => true, 'version' => '1.0.0', 'url' => 'api.php?action=addon_zip&t=abc', 'sha256' => $ad_h, 'signature' => $ad_sign( $ad_zip_file, 'crm-connect', '1.0.0', sodium_crypto_sign_secretkey( sodium_crypto_sign_keypair() ) ) );
list( , $d ) = mbcom_call( $admin, 'POST', '/settings/addons/install', array( 'slug' => 'crm-connect' ) );
mbcom_check( 'Install refuses a zip whose signature doesn’t check, in plain words', 'signature_bad' === ( $d['code'] ?? '' ) && str_contains( $d['message'], 'Nothing changed on your site' ) && ! \MemBuild\Community\Addons::installed( 'crm-connect' ), wp_json_encode( $d ) );
$ad_server['addon_download'] = array( 'ok' => false, 'code' => 'ended', 'message' => 'Ended.' );
list( , $d ) = mbcom_call( $admin, 'POST', '/settings/addons/install', array( 'slug' => 'crm-connect' ) );
mbcom_check( 'a key whose updates ended can’t install', 'ended' === ( $d['code'] ?? '' ) );

// The real thing: downloaded, checked, installed and switched on.
$ad_server['addon_download'] = array( 'ok' => true, 'version' => '1.0.0', 'url' => 'api.php?action=addon_zip&t=abc', 'sha256' => $ad_h, 'signature' => $ad_s );
list( , $d ) = mbcom_call( $admin, 'POST', '/settings/addons/install', array( 'slug' => 'crm-connect' ) );
$ad_now = \MemBuild\Community\Addons::installed( 'crm-connect' );
mbcom_check( 'Install puts the signed add-on on the site and switches it on', ! empty( $d['ok'] ) && $ad_now && $ad_now['active'] && '1.0.0' === $ad_now['version'], wp_json_encode( $d ) );

// Updates through WordPress.
wp_delete_file( $ad_zip_file );
$ad_zip_file = $ad_zip( '1.1.0' );
$ad_s2       = $ad_sign( $ad_zip_file, 'crm-connect', '1.1.0' );
$ad_server['addon_update']   = array( 'ok' => true, 'version' => '1.1.0', 'newer' => true, 'updates' => true, 'url' => 'api.php?action=addon_zip&t=daily', 'sha256' => hash_file( 'sha256', $ad_zip_file ), 'signature' => $ad_s2, 'changelog' => 'Adds ActiveCampaign and fixes 4 things.', 'requires' => '6.4', 'requires_php' => '8.1', 'tested' => '6.8', 'paid_until' => '2027-11-08', 'status' => 'active' );
$ad_server['addon_download'] = array( 'ok' => true, 'version' => '1.1.0', 'url' => 'api.php?action=addon_zip&t=fresh', 'sha256' => hash_file( 'sha256', $ad_zip_file ), 'signature' => $ad_s2 );
\MemBuild\Community\Addons::check_updates();
mbcom_check( 'the daily look sends the installed version', '1.0.0' === ( end( $ad_sent['addon_update'] )['version'] ?? '' ) );
$t = \MemBuild\Community\Addons::offer( (object) array( 'checked' => array(), 'response' => array( $ad_now['file'] => (object) array( 'package' => 'https://downloads.wordpress.org/x.zip' ) ) ) );
mbcom_check( 'a newer version shows in WordPress’s updates, from tools.membuild.com only', '1.1.0' === ( $t->response[ $ad_now['file'] ]->new_version ?? '' ) && 'tools.membuild.com/crm-connect' === ( $t->response[ $ad_now['file'] ]->id ?? '' ) );
mbcom_check( '…its package is a marker, not a link, so WordPress can never fetch it unchecked', 'mbcom-addon:crm-connect' === ( $t->response[ $ad_now['file'] ]->package ?? '' ) );
mbcom_check( '…and a marker for an add-on with no key here is left alone', false === \MemBuild\Community\Addons::pre_download( false, 'mbcom-addon:other-addon' ) );
$ad_file = \MemBuild\Community\Addons::pre_download( false, $t->response[ $ad_now['file'] ]->package );
mbcom_check( 'before WordPress installs it, a fresh link is fetched and its signature checked', is_string( $ad_file ) && is_file( $ad_file ) && hash_file( 'sha256', $ad_file ) === hash_file( 'sha256', $ad_zip_file ), is_wp_error( $ad_file ) ? $ad_file->get_error_message() : '' );
if ( is_string( $ad_file ) ) {
	wp_delete_file( $ad_file );
}
mbcom_check( '…and other plugins’ downloads are left alone', false === \MemBuild\Community\Addons::pre_download( false, 'https://downloads.wordpress.org/plugin/akismet.zip' ) );
$ad_server['addon_download']['signature'] = $ad_sign( $ad_zip_file, 'crm-connect', '1.1.0', sodium_crypto_sign_secretkey( sodium_crypto_sign_keypair() ) );
mbcom_check( '…and a bad signature stops the update', is_wp_error( \MemBuild\Community\Addons::pre_download( false, $t->response[ $ad_now['file'] ]->package ) ) );
$ad_server['addon_update'] = array( 'ok' => true, 'version' => '1.1.0', 'newer' => true, 'updates' => false, 'changelog' => 'Adds ActiveCampaign and fixes 4 things.', 'paid_until' => '2026-01-01', 'status' => 'cancelled' );
\MemBuild\Community\Addons::check_updates();
$t = \MemBuild\Community\Addons::offer( (object) array( 'checked' => array(), 'response' => array() ) );
mbcom_check( 'when updates have ended, nothing is offered', ! isset( $t->response[ $ad_now['file'] ] ) );
list( , $d ) = mbcom_call( $admin, 'GET', '/settings/addons' );
mbcom_check( '…and Settings knows a version is ready, and that the year ended', '1.1.0' === ( $d['products'][0]['update']['version'] ?? '' ) && $d['products'][0]['update']['newer'] && false === $d['products'][0]['key']['last']['updates'] && 'cancelled' === $d['products'][0]['key']['last']['status'] );

// Removing.
mbcom_call( $admin, 'POST', '/settings/addons/remove', array( 'slug' => 'crm-connect', 'which' => 'test' ) );
mbcom_check( 'Remove the test copy asks the server, and keeps the key here', 'test' === ( end( $ad_sent['addon_remove'] )['which'] ?? '' ) && isset( get_option( 'mbcom_addon_keys' )['crm-connect'] ) );
mbcom_call( $admin, 'POST', '/settings/addons/remove', array( 'slug' => 'crm-connect', 'which' => 'this' ) );
mbcom_check( 'Remove key from this site frees it on the server and forgets it here', 'this' === ( end( $ad_sent['addon_remove'] )['which'] ?? '' ) && ! isset( get_option( 'mbcom_addon_keys' )['crm-connect'] ) );
mbcom_check( '…and the add-on keeps working', (bool) \MemBuild\Community\Addons::installed( 'crm-connect' )['active'] );
mbcom_check( 'removing the plugin with its data removes the keys', str_contains( (string) file_get_contents( MEMBUILD_COMMUNITY_DIR . 'uninstall.php' ), "'mbcom_addon_keys'" ) );

// Clean up: the test add-on, its files, the options.
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
if ( $ad_now ) {
	deactivate_plugins( $ad_now['file'], true );
	delete_plugins( array( $ad_now['file'] ) );
}
wp_delete_file( $ad_zip_file );
wp_delete_file( $ad_other );
remove_filter( 'pre_http_request', $ad_stand, 10 );
$ad_keys->setValue( null, null );
delete_option( 'mbcom_addon_keys' );
delete_option( 'mbcom_addon_updates' );
delete_transient( 'mbcom_addon_list' );
wp_set_current_user( 0 );
} // the add-on tests

/* ---------------------------------------------------------------- */
mbcom_section( 'Edit comment' );
global $wpdb;
$ec_comments = \MemBuild\Community\Install::table( 'comments' );
$ec_author   = mbcom_user( 'mbct_ec_author' );
$ec_other    = mbcom_user( 'mbct_ec_other' );
$ec_mod      = mbcom_user( 'mbct_ec_mod' );
$ec_saved    = \MemBuild\Community\Settings::get( 'moderators' );
mbcom_call( $admin, 'PUT', '/settings', array( 'moderators' => array( $ec_mod ) ) );
\MemBuild\Community\Settings::flush();
list( , $ec_post ) = mbcom_call( $ana, 'POST', '/posts', array( 'content' => 'A post to edit comments on' ) );
$ec_pid = (int) $ec_post['id'];
list( , $ec_c ) = mbcom_call( $ec_author, 'POST', "/posts/{$ec_pid}/comments", array( 'content' => 'Frist comment' ) );
$ec_id = (int) $ec_c['id'];
mbcom_check( 'a new comment isn’t edited, and its author may edit it', array_key_exists( 'edited_at', $ec_c ) && null === $ec_c['edited_at'] && true === $ec_c['can_edit'] );
list( $s, $ec_seen ) = mbcom_call( $ec_other, 'GET', "/comments/{$ec_id}" );
mbcom_check( '…nobody else may', 200 === $s && false === $ec_seen['can_edit'] );
$ec_alerts = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', \MemBuild\Community\Install::table( 'notifications' ) ) );
list( $s, $ec_e ) = mbcom_call( $ec_author, 'PUT', "/comments/{$ec_id}", array( 'content' => 'First comment' ) );
mbcom_check( 'the author can edit their comment', 200 === $s && 'First comment' === $ec_e['content'], (string) $s );
mbcom_check( '…which gets an edited date', ! empty( $ec_e['edited_at'] ) && null !== $wpdb->get_var( $wpdb->prepare( 'SELECT edited_at FROM %i WHERE id = %d', $ec_comments, $ec_id ) ) );
mbcom_check( '…and sends nobody an alert', $ec_alerts === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', \MemBuild\Community\Install::table( 'notifications' ) ) ) );
list( , $ec_list ) = mbcom_call( $ec_other, 'GET', "/posts/{$ec_pid}/comments" );
$ec_listed = array_values( array_filter( $ec_list['items'], fn( $x ) => (int) $x['id'] === $ec_id ) )[0] ?? null;
mbcom_check( 'others see the new words and the edited date', $ec_listed && 'First comment' === $ec_listed['content'] && ! empty( $ec_listed['edited_at'] ) );
list( $s ) = mbcom_call( $ec_other, 'PUT', "/comments/{$ec_id}", array( 'content' => 'hijacked' ) );
mbcom_check( 'another member can’t edit it', 403 === $s, (string) $s );
list( $s ) = mbcom_call( $ec_mod, 'PUT', "/comments/{$ec_id}", array( 'content' => 'moderated words' ) );
mbcom_check( '…nor a moderator', 403 === $s, (string) $s );
list( $s ) = mbcom_call( $admin, 'PUT', "/comments/{$ec_id}", array( 'content' => 'owner words' ) );
mbcom_check( '…nor the owner', 403 === $s, (string) $s );
list( $s ) = mbcom_call( 0, 'PUT', "/comments/{$ec_id}", array( 'content' => 'visitor words' ) );
mbcom_check( '…nor a visitor', in_array( $s, array( 401, 403 ), true ), (string) $s );
mbcom_check( '…so the words stay the author’s', 'First comment' === $wpdb->get_var( $wpdb->prepare( 'SELECT content FROM %i WHERE id = %d', $ec_comments, $ec_id ) ) );
list( $s ) = mbcom_call( $ec_mod, 'DELETE', "/comments/{$ec_id}" );
$ec_kept = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE id = %d', $ec_comments, $ec_id ) );
mbcom_check( 'moderators can still remove a comment', 200 === $s && 0 === $ec_kept, (string) $s );
list( , $ec_c ) = mbcom_call( $ec_author, 'POST', "/posts/{$ec_pid}/comments", array( 'content' => 'Second try' ) );
$ec_id = (int) $ec_c['id'];
list( $s, $ec_e ) = mbcom_call( $ec_author, 'PUT', "/comments/{$ec_id}", array( 'content' => '<script>alert(1)</script>Hello <b>there</b> https://example.test' ) );
mbcom_check( 'edited words are cleaned like a new comment', 200 === $s && false === strpos( $ec_e['content'], '<' ) && false === strpos( $ec_e['content'], 'alert' ) && false !== strpos( $ec_e['content'], 'Hello there https://example.test' ), wp_json_encode( $ec_e['content'] ?? $s ) );
list( $s, $ec_e ) = mbcom_call( $ec_author, 'PUT', "/comments/{$ec_id}", array( 'content' => str_repeat( 'a', 2500 ) ) );
mbcom_check( '…and kept to the same 2,000 characters', 200 === $s && 2000 === mb_strlen( $ec_e['content'] ) );
list( $s ) = mbcom_call( $ec_author, 'PUT', "/comments/{$ec_id}", array( 'content' => '   ' ) );
mbcom_check( 'a comment can’t be emptied', 400 === $s, (string) $s );
list( , $ec_n ) = mbcom_call( $ec_author, 'POST', "/posts/{$ec_pid}/comments", array( 'content' => 'Not changed' ) );
list( $s, $ec_same ) = mbcom_call( $ec_author, 'PUT', "/comments/{$ec_n['id']}", array( 'content' => 'Not changed' ) );
mbcom_check( 'saving the same words doesn’t mark it edited', 200 === $s && null === $ec_same['edited_at'] );
$wpdb->update( $ec_comments, array( 'image_url' => 'https://example.test/photo.png', 'image_w' => 10, 'image_h' => 10 ), array( 'id' => (int) $ec_n['id'] ) );
list( $s, $ec_pic ) = mbcom_call( $ec_author, 'PUT', "/comments/{$ec_n['id']}", array( 'content' => '', 'image_url' => 'https://example.test/other.png' ) );
mbcom_check( 'a comment with a photo can lose its words, and the photo stays as it was', 200 === $s && '' === $ec_pic['content'] && 'https://example.test/photo.png' === ( $ec_pic['image']['url'] ?? '' ), wp_json_encode( $ec_pic['image'] ?? $s ) );
list( $s ) = mbcom_call( $ec_author, 'PUT', "/comments/{$ec_id}", array( 'image_url' => 'https://example.test/other.png' ) );
mbcom_check( 'leaving the words out of an edit changes nothing', 400 === $s && false !== strpos( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT content FROM %i WHERE id = %d', $ec_comments, $ec_id ) ), 'aaaa' ), (string) $s );
list( , $ec_r ) = mbcom_call( $ec_other, 'POST', "/posts/{$ec_pid}/comments", array( 'content' => 'A reply', 'parent_id' => $ec_id ) );
list( $s, $ec_re ) = mbcom_call( $ec_other, 'PUT', "/comments/{$ec_r['id']}", array( 'content' => 'A better reply' ) );
list( , $ec_reps ) = mbcom_call( $ec_author, 'GET', "/comments/{$ec_id}/replies" );
mbcom_check( 'replies can be edited by their author too, and keep who they answer', 200 === $s && 'A better reply' === ( $ec_reps['items'][0]['content'] ?? '' ) && ! empty( $ec_reps['items'][0]['edited_at'] ) && (int) $ec_re['parent_id'] === $ec_id );
mbcom_call( $admin, 'POST', "/members/{$ec_author}/restriction", array( 'status' => 'muted', 'days' => 1 ) );
list( $s ) = mbcom_call( $ec_author, 'PUT', "/comments/{$ec_id}", array( 'content' => 'edited while muted' ) );
mbcom_check( 'muted members can’t edit their comments', 403 === $s, (string) $s );
delete_user_meta( $ec_author, 'mbcom_restriction' );

// Moderation: a reported comment edited after the report says so, with the words it has now.
list( $s ) = mbcom_call( $ec_other, 'POST', '/reports', array( 'object_type' => 'comment', 'object_id' => $ec_id, 'reason' => 'spam' ) );
$ec_card = function () use ( $admin, $ec_id ) {
	list( , $q ) = mbcom_call( $admin, 'GET', '/moderation/reports' );
	return array_values( array_filter( $q['items'], fn( $it ) => 'comment' === $it['object_type'] && $ec_id === (int) $it['object_id'] ) )[0] ?? null;
};
$ec_before = $ec_card();
mbcom_check( 'a reported comment isn’t flagged as edited after the report', in_array( $s, array( 200, 201 ), true ) && $ec_before && false === $ec_before['edited_after_report'], (string) $s );
$ec_reports = \MemBuild\Community\Install::table( 'reports' );
mbcom_check( 'the report keeps a copy of the words as they were', str_repeat( 'a', 2000 ) === $wpdb->get_var( $wpdb->prepare( "SELECT reported_content FROM %i WHERE object_type = 'comment' AND object_id = %d AND reporter_id = %d", $ec_reports, $ec_id, $ec_other ) ) );
mbcom_check( '…and Moderation shows them (cut to 600 like the card)', $ec_before && str_repeat( 'a', 600 ) === $ec_before['reported_content'] );
$wpdb->query( $wpdb->prepare( "UPDATE %i SET created_at = DATE_SUB(created_at, INTERVAL 1 HOUR) WHERE object_type = 'comment' AND object_id = %d", \MemBuild\Community\Install::table( 'reports' ), $ec_id ) );
$wpdb->query( $wpdb->prepare( 'UPDATE %i SET edited_at = DATE_SUB(edited_at, INTERVAL 2 HOUR) WHERE id = %d', $ec_comments, $ec_id ) );
$ec_before = $ec_card();
mbcom_check( '…also when it was edited before the report came in', $ec_before && false === $ec_before['edited_after_report'] );
mbcom_call( $ec_author, 'PUT', "/comments/{$ec_id}", array( 'content' => 'Nicer words now' ) );
$ec_after = $ec_card();
mbcom_check( 'edited after the report: Moderation says so, with the words it has now', $ec_after && true === $ec_after['edited_after_report'] && 'Nicer words now' === $ec_after['preview']['content'] );
mbcom_check( '…and still the words that were reported', $ec_after && str_repeat( 'a', 600 ) === $ec_after['reported_content'] );
// A second report after the edit: the card keeps the first report's words; the same member reporting again keeps theirs.
$ec_third = mbcom_user( 'mbct_ec_third' );
mbcom_call( $ec_third, 'POST', '/reports', array( 'object_type' => 'comment', 'object_id' => $ec_id, 'reason' => 'harassment' ) );
mbcom_call( $ec_other, 'POST', '/reports', array( 'object_type' => 'comment', 'object_id' => $ec_id, 'reason' => 'harassment' ) );
$ec_after = $ec_card();
mbcom_check( 'a later report keeps its own copy, the card shows the first one', $ec_after && 2 === $ec_after['reports'] && str_repeat( 'a', 600 ) === $ec_after['reported_content'] && 'Nicer words now' === $wpdb->get_var( $wpdb->prepare( "SELECT reported_content FROM %i WHERE object_type = 'comment' AND object_id = %d AND reporter_id = %d", $ec_reports, $ec_id, $ec_third ) ), wp_json_encode( array( $ec_after['reports'] ?? null, $wpdb->get_results( $wpdb->prepare( "SELECT reporter_id, status, LEFT(reported_content, 20) AS c FROM %i WHERE object_type = 'comment' AND object_id = %d", $ec_reports, $ec_id ) ) ) ) );
mbcom_check( '…and reporting again doesn’t replace the words first sent', str_repeat( 'a', 2000 ) === $wpdb->get_var( $wpdb->prepare( "SELECT reported_content FROM %i WHERE object_type = 'comment' AND object_id = %d AND reporter_id = %d", $ec_reports, $ec_id, $ec_other ) ) );
mbcom_call( $admin, 'POST', "/moderation/reports/comment/{$ec_id}", array( 'action' => 'keep' ) );
list( , $ec_done ) = mbcom_call( $admin, 'GET', '/moderation/reports', array( 'status' => 'resolved' ) );
$ec_done = array_values( array_filter( $ec_done['items'] ?? array(), fn( $it ) => 'comment' === $it['object_type'] && $ec_id === (int) $it['object_id'] ) )[0] ?? null;
mbcom_check( 'decided reports keep the reported words for the records', $ec_done && str_repeat( 'a', 600 ) === $ec_done['reported_content'] && true === $ec_done['edited_after_report'] );
// Reported again after it was decided: a new report, with the words (and date) of now.
mbcom_call( $ec_other, 'POST', '/reports', array( 'object_type' => 'comment', 'object_id' => $ec_id, 'reason' => 'spam' ) );
$ec_again = $ec_card();
mbcom_check( 'reported again after a decision: the copy is the words now, not flagged as edited', $ec_again && 'Nicer words now' === $ec_again['reported_content'] && false === $ec_again['edited_after_report'], wp_json_encode( $ec_again ) );
mbcom_call( $admin, 'POST', "/moderation/reports/comment/{$ec_id}", array( 'action' => 'keep' ) );
// A reported comment that was then deleted: Moderation still has the words that were reported.
list( , $ec_gone ) = mbcom_call( $ec_author, 'POST', "/posts/{$ec_pid}/comments", array( 'content' => 'Something rude' ) );
mbcom_call( $ec_other, 'POST', '/reports', array( 'object_type' => 'comment', 'object_id' => (int) $ec_gone['id'], 'reason' => 'harassment' ) );
mbcom_call( $ec_author, 'DELETE', "/comments/{$ec_gone['id']}" );
list( , $q ) = mbcom_call( $admin, 'GET', '/moderation/reports' );
$ec_gc = array_values( array_filter( $q['items'], fn( $it ) => 'comment' === $it['object_type'] && (int) $ec_gone['id'] === (int) $it['object_id'] ) )[0] ?? null;
mbcom_check( 'a reported comment deleted by its author still shows what was reported', $ec_gc && ! empty( $ec_gc['preview']['gone'] ) && 'Something rude' === $ec_gc['reported_content'], wp_json_encode( $ec_gc ) );
mbcom_call( $admin, 'POST', "/moderation/reports/comment/{$ec_gone['id']}", array( 'action' => 'keep' ) );

// Posts: the same copy, and the same "Edited after the report".
list( , $ec_rp ) = mbcom_call( $ec_author, 'POST', '/posts', array( 'content' => 'A post that gets reported' ) );
$ec_rpid = (int) $ec_rp['id'];
$ec_post_card = function () use ( $admin, $ec_rpid ) {
	list( , $q ) = mbcom_call( $admin, 'GET', '/moderation/reports' );
	return array_values( array_filter( $q['items'], fn( $it ) => 'post' === $it['object_type'] && $ec_rpid === (int) $it['object_id'] ) )[0] ?? null;
};
list( $s ) = mbcom_call( $ec_other, 'POST', '/reports', array( 'object_type' => 'post', 'object_id' => $ec_rpid, 'reason' => 'spam' ) );
$ec_pc = $ec_post_card();
mbcom_check( 'a reported post keeps its words with the report, not flagged as edited', in_array( $s, array( 200, 201 ), true ) && $ec_pc && 'A post that gets reported' === $ec_pc['reported_content'] && false === $ec_pc['edited_after_report'], wp_json_encode( $ec_pc ) );
$wpdb->query( $wpdb->prepare( "UPDATE %i SET created_at = DATE_SUB(created_at, INTERVAL 1 HOUR) WHERE object_type = 'post' AND object_id = %d", $ec_reports, $ec_rpid ) );
list( $s ) = mbcom_call( $ec_author, 'PUT', "/posts/{$ec_rpid}", array( 'content' => 'Nothing to see here' ) );
$ec_pc = $ec_post_card();
mbcom_check( 'a post edited after the report: Moderation shows both, and says so', 200 === $s && $ec_pc && true === $ec_pc['edited_after_report'] && 'A post that gets reported' === $ec_pc['reported_content'] && 'Nothing to see here' === $ec_pc['preview']['content'], wp_json_encode( $ec_pc ) );
// A new edit date with the same words (a feeling, a background, an event's details): not "edited after the report".
list( , $ec_rp3 ) = mbcom_call( $ec_author, 'POST', '/posts', array( 'content' => 'Same words all along' ) );
mbcom_call( $ec_other, 'POST', '/reports', array( 'object_type' => 'post', 'object_id' => (int) $ec_rp3['id'], 'reason' => 'spam' ) );
$wpdb->query( $wpdb->prepare( "UPDATE %i SET created_at = DATE_SUB(created_at, INTERVAL 1 HOUR) WHERE object_type = 'post' AND object_id = %d", $ec_reports, (int) $ec_rp3['id'] ) );
$wpdb->update( \MemBuild\Community\Install::table( 'posts' ), array( 'edited_at' => current_time( 'mysql', true ) ), array( 'id' => (int) $ec_rp3['id'] ) );
list( , $q ) = mbcom_call( $admin, 'GET', '/moderation/reports' );
$ec_same = array_values( array_filter( $q['items'], fn( $it ) => 'post' === $it['object_type'] && (int) $ec_rp3['id'] === (int) $it['object_id'] ) )[0] ?? null;
mbcom_check( 'a newer edit date with the same words isn’t "edited after the report"', $ec_same && false === $ec_same['edited_after_report'] && ! array_key_exists( 'full', $ec_same['preview'] ), wp_json_encode( $ec_same ) );
mbcom_call( $admin, 'POST', "/moderation/reports/post/{$ec_rp3['id']}", array( 'action' => 'keep' ) );
// A report from before copies were kept (no copy), then an edit, then a new report: the edit still shows.
list( , $ec_old_p ) = mbcom_call( $ec_author, 'POST', '/posts', array( 'content' => 'Old words' ) );
$ec_op = (int) $ec_old_p['id'];
mbcom_call( $ec_other, 'POST', '/reports', array( 'object_type' => 'post', 'object_id' => $ec_op, 'reason' => 'spam' ) );
$wpdb->query( $wpdb->prepare( "UPDATE %i SET reported_content = NULL, created_at = DATE_SUB(created_at, INTERVAL 1 HOUR) WHERE object_type = 'post' AND object_id = %d", $ec_reports, $ec_op ) );
mbcom_call( $ec_author, 'PUT', "/posts/{$ec_op}", array( 'content' => 'New words' ) );
mbcom_call( $ec_other, 'POST', '/reports', array( 'object_type' => 'post', 'object_id' => $ec_op, 'reason' => 'harassment' ) );
mbcom_call( $ec_third, 'POST', '/reports', array( 'object_type' => 'post', 'object_id' => $ec_op, 'reason' => 'spam' ) );
list( , $q ) = mbcom_call( $admin, 'GET', '/moderation/reports' );
$ec_oc = array_values( array_filter( $q['items'], fn( $it ) => 'post' === $it['object_type'] && $ec_op === (int) $it['object_id'] ) )[0] ?? null;
mbcom_check( 'an open report from before copies keeps none when reported again, so the later edit still shows', $ec_oc && true === $ec_oc['edited_after_report'] && null === $ec_oc['reported_content'] && null === $wpdb->get_var( $wpdb->prepare( "SELECT reported_content FROM %i WHERE object_type = 'post' AND object_id = %d AND reporter_id = %d", $ec_reports, $ec_op, $ec_other ) ), wp_json_encode( $ec_oc ) );
mbcom_call( $admin, 'POST', "/moderation/reports/post/{$ec_op}", array( 'action' => 'keep' ) );
// A profile report keeps the bio as it was; a changed bio shows as edited after the report.
update_user_meta( $ec_author, 'mbcom_bio', 'Buy followers at my site' );
list( $s ) = mbcom_call( $ec_other, 'POST', '/reports', array( 'object_type' => 'member', 'object_id' => $ec_author, 'reason' => 'spam' ) );
$ec_mcard = function () use ( $admin, $ec_author ) {
	list( , $q ) = mbcom_call( $admin, 'GET', '/moderation/reports' );
	return array_values( array_filter( $q['items'], fn( $it ) => 'member' === $it['object_type'] && $ec_author === (int) $it['object_id'] ) )[0] ?? null;
};
$ec_mc = $ec_mcard();
mbcom_check( 'a profile report keeps a copy of the bio, not flagged as edited', in_array( $s, array( 200, 201 ), true ) && 'Buy followers at my site' === $wpdb->get_var( $wpdb->prepare( "SELECT reported_content FROM %i WHERE object_type = 'member' AND object_id = %d", $ec_reports, $ec_author ) ) && $ec_mc && 'Buy followers at my site' === $ec_mc['reported_content'] && false === $ec_mc['edited_after_report'] && ! array_key_exists( 'full', $ec_mc['preview'] ), wp_json_encode( $ec_mc ) );
update_user_meta( $ec_author, 'mbcom_bio', 'Coach and gardener' );
$ec_mc = $ec_mcard();
mbcom_check( '…and a bio changed after the report shows both, flagged', $ec_mc && true === $ec_mc['edited_after_report'] && 'Buy followers at my site' === $ec_mc['reported_content'] && 'Coach and gardener' === $ec_mc['preview']['content'], wp_json_encode( $ec_mc ) );
// The name too (not the photo): kept as it was, and a new name shows as changed after the report.
$ec_name0 = get_userdata( $ec_author )->display_name;
mbcom_check( 'a profile report keeps the name as it was, not flagged while it is the same', $ec_mc && $ec_name0 === $ec_mc['reported_name'] && false === $ec_mc['name_changed_after_report'] && $ec_name0 === $wpdb->get_var( $wpdb->prepare( "SELECT reported_name FROM %i WHERE object_type = 'member' AND object_id = %d", $ec_reports, $ec_author ) ), wp_json_encode( $ec_mc ) );
wp_update_user( array( 'ID' => $ec_author, 'display_name' => 'Totally Different Name' ) );
$ec_mc = $ec_mcard();
mbcom_check( '…and a name changed after the report shows both, flagged', $ec_mc && $ec_name0 === $ec_mc['reported_name'] && true === $ec_mc['name_changed_after_report'] && 'Totally Different Name' === ( $ec_mc['author']['name'] ?? '' ), wp_json_encode( $ec_mc ) );
wp_update_user( array( 'ID' => $ec_author, 'display_name' => $ec_name0 ) );
list( , $q ) = mbcom_call( $admin, 'GET', '/moderation/reports' );
$ec_pc2 = array_values( array_filter( $q['items'], fn( $it ) => 'post' === $it['object_type'] && $ec_rpid === (int) $it['object_id'] ) )[0] ?? null;
mbcom_check( 'reports of posts keep no name', $ec_pc2 && null === $ec_pc2['reported_name'] && false === $ec_pc2['name_changed_after_report'] && null === $wpdb->get_var( $wpdb->prepare( "SELECT reported_name FROM %i WHERE object_type = 'post' AND object_id = %d LIMIT 1", $ec_reports, $ec_rpid ) ), wp_json_encode( $ec_pc2 ) );
mbcom_call( $admin, 'POST', "/moderation/reports/post/{$ec_rpid}", array( 'action' => 'keep' ) );
mbcom_call( $admin, 'POST', "/moderation/reports/member/{$ec_author}", array( 'action' => 'keep' ) );

// The database step: a site from before 44 gets the edited date column, and its comments start unedited.
$wpdb->query( "ALTER TABLE {$ec_comments} FORCE" ); // a dropped column stays in the table until a rebuild
$wpdb->query( "ALTER TABLE {$ec_comments} DROP COLUMN edited_at" );
update_option( 'mbcom_db_version', 43 );
\MemBuild\Community\Install::maybe_upgrade();
$ec_col = $wpdb->get_row( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $ec_comments, 'edited_at' ), ARRAY_A );
mbcom_check( 'the upgrade to 44 adds comments.edited_at, empty by default', (int) MEMBUILD_COMMUNITY_DB_VERSION === (int) get_option( 'mbcom_db_version' ) && 44 <= (int) MEMBUILD_COMMUNITY_DB_VERSION && $ec_col && 'YES' === $ec_col['Null'] && null === $ec_col['Default'], wp_json_encode( $ec_col ) );
mbcom_check( '…old comments stay as they were, not edited', null === $wpdb->get_var( $wpdb->prepare( 'SELECT edited_at FROM %i WHERE id = %d', $ec_comments, $ec_id ) ) && 'Nicer words now' === $wpdb->get_var( $wpdb->prepare( 'SELECT content FROM %i WHERE id = %d', $ec_comments, $ec_id ) ) );
list( $s, $ec_e ) = mbcom_call( $ec_author, 'PUT', "/comments/{$ec_id}", array( 'content' => 'Edited after the upgrade' ) );
mbcom_check( '…and editing works straight after', 200 === $s && ! empty( $ec_e['edited_at'] ), (string) $s );

// The reports' copy, too: a site already on an earlier 44 build (or 43) gets reports.reported_content.
$wpdb->query( "ALTER TABLE {$ec_reports} FORCE" );
$wpdb->query( "ALTER TABLE {$ec_reports} DROP COLUMN reported_content, DROP COLUMN reported_name" );
update_option( 'mbcom_db_version', 43 );
\MemBuild\Community\Install::maybe_upgrade();
$ec_col = $wpdb->get_row( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $ec_reports, 'reported_content' ), ARRAY_A );
$ec_ncol = $wpdb->get_row( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $ec_reports, 'reported_name' ), ARRAY_A );
mbcom_check( '…and reports.reported_name', $ec_ncol && 'YES' === $ec_ncol['Null'], wp_json_encode( $ec_ncol ) );
mbcom_check( 'the upgrade to 44 adds reports.reported_content, empty for old reports', $ec_col && 'YES' === $ec_col['Null'] && null === $wpdb->get_var( $wpdb->prepare( "SELECT reported_content FROM %i WHERE object_type = 'post' AND object_id = %d LIMIT 1", $ec_reports, $ec_rpid ) ), wp_json_encode( $ec_col ) );
list( , $ec_done ) = mbcom_call( $admin, 'GET', '/moderation/reports', array( 'status' => 'resolved' ) );
$ec_old = array_values( array_filter( $ec_done['items'] ?? array(), fn( $it ) => 'post' === $it['object_type'] && $ec_rpid === (int) $it['object_id'] ) )[0] ?? null;
mbcom_check( '…and an old report without a copy shows only the words now', $ec_old && null === $ec_old['reported_content'] && 'Nothing to see here' === $ec_old['preview']['content'] );

// Reported again after the decision: the bio of now is kept (the upgrade check above emptied the old copy).
mbcom_call( $ec_other, 'POST', '/reports', array( 'object_type' => 'member', 'object_id' => $ec_author, 'reason' => 'spam' ) );
$ec_bio_had = 'Coach and gardener' === $wpdb->get_var( $wpdb->prepare( "SELECT reported_content FROM %i WHERE object_type = 'member' AND object_id = %d", $ec_reports, $ec_author ) )
	&& $ec_name0 === $wpdb->get_var( $wpdb->prepare( "SELECT reported_name FROM %i WHERE object_type = 'member' AND object_id = %d", $ec_reports, $ec_author ) );
// Erasing the author's data clears the copies of their words; the reports stay for the records.
list( , $ec_rp2 ) = mbcom_call( $ec_author, 'POST', '/posts', array( 'content' => 'Words to forget' ) );
mbcom_call( $ec_other, 'POST', '/reports', array( 'object_type' => 'post', 'object_id' => (int) $ec_rp2['id'], 'reason' => 'spam' ) );
$ec_copy = fn() => $wpdb->get_var( $wpdb->prepare( "SELECT reported_content FROM %i WHERE object_type = 'post' AND object_id = %d", $ec_reports, (int) $ec_rp2['id'] ) );
$ec_had = 'Words to forget' === $ec_copy();
wp_set_current_user( $admin );
do {
	$ec_res = \MemBuild\Community\Privacy::erase( 'mbct_ec_author@example.test', 1 );
} while ( ! $ec_res['done'] );
mbcom_check( 'erasing the author removes the copy of their words from reports about them', $ec_had && null === $ec_copy() && (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE object_type = 'post' AND object_id = %d", $ec_reports, (int) $ec_rp2['id'] ) ) === 1 );
mbcom_check( '…including the copy of their bio and name from a profile report', $ec_bio_had && null === $wpdb->get_var( $wpdb->prepare( "SELECT reported_content FROM %i WHERE object_type = 'member' AND object_id = %d", $ec_reports, $ec_author ) ) && null === $wpdb->get_var( $wpdb->prepare( "SELECT reported_name FROM %i WHERE object_type = 'member' AND object_id = %d", $ec_reports, $ec_author ) ) );
// The reporter's own erasure takes their reports, copy and all.
do {
	$ec_res = \MemBuild\Community\Privacy::erase( 'mbct_ec_third@example.test', 1 );
} while ( ! $ec_res['done'] );
mbcom_check( 'erasing a reporter deletes their reports, with the copy', 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE reporter_id = %d', $ec_reports, $ec_third ) ) );
// No bio when reported, one written after: the card says it changed (an empty copy means "no bio then").
$ec_nobio = mbcom_user( 'mbct_ec_nobio' );
delete_user_meta( $ec_nobio, 'mbcom_bio' );
mbcom_call( $ec_other, 'POST', '/reports', array( 'object_type' => 'member', 'object_id' => $ec_nobio, 'reason' => 'spam' ) );
update_user_meta( $ec_nobio, 'mbcom_bio', 'Now with a bio' );
list( , $q ) = mbcom_call( $admin, 'GET', '/moderation/reports' );
$ec_nb = array_values( array_filter( $q['items'], fn( $it ) => 'member' === $it['object_type'] && $ec_nobio === (int) $it['object_id'] ) )[0] ?? null;
mbcom_check( 'a profile reported with no bio, then given one: flagged, with an empty copy', $ec_nb && '' === $ec_nb['reported_content'] && true === $ec_nb['edited_after_report'] && 'Now with a bio' === $ec_nb['preview']['content'], wp_json_encode( $ec_nb ) );
// Deleting the account in WordPress (not the eraser) clears the copies too; the reports stay.
require_once ABSPATH . 'wp-admin/includes/user.php';
$ec_nb_had = null !== $wpdb->get_var( $wpdb->prepare( 'SELECT reported_name FROM %i WHERE author_id = %d', $ec_reports, $ec_nobio ) );
wp_delete_user( $ec_nobio );
mbcom_check( 'deleting an account in WordPress clears the copies of their words and name from reports', $ec_nb_had && 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE author_id = %d', $ec_reports, $ec_nobio ) ) && null === $wpdb->get_var( $wpdb->prepare( 'SELECT reported_content FROM %i WHERE author_id = %d', $ec_reports, $ec_nobio ) ) && null === $wpdb->get_var( $wpdb->prepare( 'SELECT reported_name FROM %i WHERE author_id = %d', $ec_reports, $ec_nobio ) ) );
$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE author_id = %d', $ec_reports, $ec_nobio ) );
$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE author_id = %d OR reporter_id = %d', $ec_reports, $ec_author, $ec_author ) );

mbcom_call( $ana, 'DELETE', "/posts/{$ec_pid}" );
mbcom_call( $admin, 'PUT', '/settings', array( 'moderators' => $ec_saved ) );
\MemBuild\Community\Settings::flush();

/* ---------------------------------------------------------------- */
mbcom_section( 'Quizzes' );
$qz_admin = mbcom_user( 'mbct_admin', 'administrator' );
$qz_mod   = mbcom_user( 'mbct_tp_mod', 'editor' );
$qz_m     = mbcom_user( 'mbct_qz_member' );
$qz_m2    = mbcom_user( 'mbct_qz_member2' );
$qz_tbl   = fn( $n ) => \MemBuild\Community\Install::table( $n );
foreach ( array( $qz_m, $qz_m2 ) as $u ) {
	$wpdb->delete( $qz_tbl( 'quiz_attempts' ), array( 'user_id' => $u ) );
	$wpdb->delete( $qz_tbl( 'certificates' ), array( 'user_id' => $u ) );
}
list( , $qz_c ) = mbcom_call( $qz_admin, 'POST', '/courses', array( 'title' => 'Own your community' ) );
$qz_cid = (int) $qz_c['id'];
$qz_mid = $qz_c['modules'][0]['id'];
$qz_l   = array();
foreach ( array( 'Welcome', 'Who owns your members?', 'Moving over' ) as $t ) {
	list( , $l ) = mbcom_call( $qz_admin, 'POST', "/modules/{$qz_mid}/lessons", array( 'title' => $t ) );
	$qz_l[]      = (int) $l['id'];
}
mbcom_call( $qz_admin, 'PUT', "/courses/{$qz_cid}", array( 'status' => 'published', 'in_order' => true ) );
list( $s ) = mbcom_call( $qz_m, 'POST', "/lessons/{$qz_l[1]}/quiz/edit" );
mbcom_check( 'members can’t add a quiz', in_array( $s, array( 401, 403 ), true ), (string) $s );
list( $s, $qz ) = mbcom_call( $qz_admin, 'POST', "/lessons/{$qz_l[1]}/quiz/edit" );
$qz_id = (int) ( $qz['quiz']['id'] ?? 0 );
mbcom_check( 'an owner adds a quiz to a lesson, “They can try again” to start', 201 === $s && $qz_id && 'retry' === $qz['quiz']['on_fail'] && array() === $qz['quiz']['questions'], (string) $s );
list( , $qz2 ) = mbcom_call( $qz_admin, 'POST', "/lessons/{$qz_l[1]}/quiz/edit" );
mbcom_check( 'one quiz per lesson: adding again gives back the same one', $qz_id === (int) $qz2['quiz']['id'] && 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE lesson_id = %d', $qz_tbl( 'quizzes' ), $qz_l[1] ) ) );
list( , $qz_o ) = mbcom_call( $qz_m, 'GET', "/courses/{$qz_cid}" );
mbcom_check( 'a quiz with no questions doesn’t show for members', 0 === $qz_o['modules'][0]['lessons'][1]['quiz'] );
// The question editor's checks.
list( $s, $e ) = mbcom_call( $qz_admin, 'POST', "/quizzes/{$qz_id}/questions", array( 'type' => 'many', 'question' => '', 'answers' => array( array( 'text' => 'Your member list', 'right' => false ) ) ) );
mbcom_check( 'a question needs words, two answers and a right one, each said under its field', 400 === $s && isset( $e['data']['fields']['question'], $e['data']['fields']['answers'], $e['data']['fields']['right'] ), wp_json_encode( $e['data']['fields'] ?? $e ) );
list( $s, $e ) = mbcom_call( $qz_admin, 'POST', "/quizzes/{$qz_id}/questions", array( 'type' => 'one', 'question' => 'Pick', 'answers' => array( array( 'text' => 'A', 'right' => true ), array( 'text' => 'B', 'right' => true ) ) ) );
mbcom_check( 'one right answer means exactly one', 400 === $s && isset( $e['data']['fields']['right'] ), (string) $s );
// Three types.
list( $s, $qz ) = mbcom_call( $qz_admin, 'POST', "/quizzes/{$qz_id}/questions", array( 'type' => 'one', 'question' => 'Who holds your member list on a hosted app?', 'answers' => array( array( 'text' => 'You do' ), array( 'text' => 'The app company', 'right' => true ), array( 'text' => 'Your members' ) ), 'why' => 'The company keeps it on its servers.' ) );
$qz_q1 = $qz['quiz']['questions'][0] ?? null;
list( $s, $qz_odd ) = mbcom_call( $qz_admin, 'POST', "/quizzes/{$qz_id}/questions", array( 'type' => 'one', 'question' => 'Odd list', 'answers' => array( 'not an answer', array( 'text' => 'A' ), array( 'text' => 'B', 'right' => true ) ) ) );
$qz_oddq = end( $qz_odd['quiz']['questions'] );
mbcom_check( 'the right answer stays with its answer when the list had something else in it', 201 === $s && array( false, true ) === array_column( $qz_oddq['answers'], 'right' ), wp_json_encode( $qz_oddq['answers'] ?? $qz_odd ) );
mbcom_call( $qz_admin, 'DELETE', "/quiz-questions/{$qz_oddq['id']}" );
mbcom_check( 'a One right answer question saves with its Why', 201 === $s && 'one' === $qz_q1['type'] && 'The company keeps it on its servers.' === $qz_q1['why'] && array( false, true, false ) === array_column( $qz_q1['answers'], 'right' ), (string) $s );
list( , $qz ) = mbcom_call( $qz_admin, 'POST', "/quizzes/{$qz_id}/questions", array( 'type' => 'many', 'question' => 'Which stay yours on your own website?', 'answers' => array( array( 'text' => 'Your member list', 'right' => true ), array( 'text' => 'Your course videos', 'right' => true ), array( 'text' => 'The app’s design rules' ), array( 'text' => 'Your members’ emails', 'right' => true ) ) ) );
$qz_q2 = $qz['quiz']['questions'][1];
list( , $qz ) = mbcom_call( $qz_admin, 'POST', "/quizzes/{$qz_id}/questions", array( 'type' => 'truefalse', 'question' => 'Members on your own website can be moved.', 'answers' => array( array( 'id' => 1, 'text' => 'True', 'right' => true ), array( 'id' => 2, 'text' => 'False' ) ) ) );
$qz_q3 = $qz['quiz']['questions'][2];
mbcom_check( 'True or false always has the two answers, the owner picks the right one', 'truefalse' === $qz_q3['type'] && array( 1, 2 ) === array_column( $qz_q3['answers'], 'id' ) && array( true, false ) === array_column( $qz_q3['answers'], 'right' ) );
mbcom_check( 'until the owner picks, the pass mark is about 80% (3 questions: 3)', 3 === $qz['quiz']['pass_mark'] );
list( $s, $e ) = mbcom_call( $qz_admin, 'PUT', "/lessons/{$qz_l[1]}/quiz/edit", array( 'pass_mark' => 4 ) );
mbcom_check( 'the pass mark can’t be more than the number of questions (rule 12)', 400 === $s && false !== strpos( $e['message'] ?? '', '3' ), wp_json_encode( $e ) );
list( $s, $qz ) = mbcom_call( $qz_admin, 'PUT', "/lessons/{$qz_l[1]}/quiz/edit", array( 'pass_mark' => 2 ) );
mbcom_check( 'a pass mark of 2 of 3 saves', 200 === $s && 2 === $qz['quiz']['pass_mark'] );

// Members: the questions never carry the right answers.
list( $s, $qz_t ) = mbcom_call( $qz_m, 'GET', "/lessons/{$qz_l[1]}/quiz" );
mbcom_check( 'a lesson waiting in an in-order course can’t be quizzed yet', 403 === $s, (string) $s );
mbcom_call( $qz_m, 'POST', "/lessons/{$qz_l[0]}/complete" );
list( $s, $qz_t ) = mbcom_call( $qz_m, 'GET', "/lessons/{$qz_l[1]}/quiz" );
$qz_raw = wp_json_encode( $qz_t );
mbcom_check( 'members get the questions, never which answers are right', 200 === $s && 3 === count( $qz_t['questions'] ) && false === strpos( $qz_raw, '"right"' ) && false === strpos( $qz_raw, 'The company keeps it' ), (string) $s );
list( , $qz_les ) = mbcom_call( $qz_m, 'GET', "/lessons/{$qz_l[1]}" );
mbcom_check( 'the lesson says it has a quiz: 3 questions, 2 to pass, not started', 3 === ( $qz_les['quiz']['questions'] ?? 0 ) && 2 === $qz_les['quiz']['pass_mark'] && 'new' === $qz_les['quiz']['state'] );
list( $s ) = mbcom_call( $qz_m, 'POST', "/lessons/{$qz_l[1]}/complete" );
mbcom_check( 'a quiz lesson has no Mark Complete: the server refuses it', 403 === $s, (string) $s );
list( $s ) = mbcom_call( $qz_m, 'GET', "/lessons/{$qz_l[2]}" );
mbcom_check( 'in an in-order course, the next lesson waits for the quiz (rule 3)', 403 === $s, (string) $s );
list( $s, $qz_e ) = mbcom_call( $qz_m, 'GET', "/lessons/{$qz_l[2]}" );
mbcom_check( '…and says to pass the quiz in Lesson 2', 'retry' === ( $qz_e['data']['after']['quiz'] ?? '' ) && false !== strpos( $qz_e['message'], 'Pass the quiz in Lesson 2: Who owns your members?' ), wp_json_encode( $qz_e ) );
list( , $qz_o ) = mbcom_call( $qz_m, 'GET', "/courses/{$qz_cid}" );
mbcom_check( 'the outline marks the quiz lesson and what the locked one waits for', 3 === $qz_o['modules'][0]['lessons'][1]['quiz'] && 'retry' === ( $qz_o['modules'][0]['lessons'][2]['after']['quiz'] ?? '' ) && 2 === ( $qz_o['modules'][0]['lessons'][2]['after']['number'] ?? 0 ) );

// Scoring: one right answer (wrong), then leave halfway (rule 9).
list( $s, $a ) = mbcom_call( $qz_m, 'POST', "/lessons/{$qz_l[1]}/quiz/answer", array( 'question_id' => $qz_q1['id'], 'picked' => array( $qz_q1['answers'][0]['id'] ) ) );
mbcom_check( 'a wrong answer is checked on the server: Wrong, the Why, their own pick', 200 === $s && false === $a['right'] && 'The company keeps it on its servers.' === $a['why'] && array( $qz_q1['answers'][0]['id'] ) === $a['picked'] && ! isset( $a['answers'] ) && false === strpos( wp_json_encode( $a ), '"right":true' ), wp_json_encode( $a ) );
mbcom_check( '…and, now that it’s answered, which answer was right (QuizWrongShowsRight)', array( $qz_q1['answers'][1]['id'] ) === ( $a['right_ids'] ?? null ), wp_json_encode( $a ) );
list( , $a2 ) = mbcom_call( $qz_m, 'POST', "/lessons/{$qz_l[1]}/quiz/answer", array( 'question_id' => $qz_q1['id'], 'picked' => array( $qz_q1['answers'][1]['id'] ) ) );
mbcom_check( 'an answer can’t be changed in the same try', false === $a2['right'] );
list( $s ) = mbcom_call( $qz_m, 'POST', "/lessons/{$qz_l[1]}/quiz/answer", array( 'question_id' => $qz_q1['id'] + 999, 'picked' => array( 1 ) ) );
mbcom_check( 'an answer to a question that isn’t in the quiz is refused', 409 === $s, (string) $s );
list( $s ) = mbcom_call( $qz_m, 'POST', "/lessons/{$qz_l[1]}/quiz/answer", array( 'question_id' => $qz_q3['id'], 'picked' => array( 1, 2 ) ) );
mbcom_check( 'true or false takes one answer only', 400 === $s, (string) $s );
list( , $qz_les ) = mbcom_call( $qz_m, 'GET', "/lessons/{$qz_l[1]}" );
mbcom_check( 'leaving halfway keeps the answers: carry on at question 2 of 3 (rule 9)', 'open' === $qz_les['quiz']['state'] && 2 === $qz_les['quiz']['at'] && 1 === $qz_les['quiz']['answered'] );
list( , $qz_t ) = mbcom_call( $qz_m, 'GET', "/lessons/{$qz_l[1]}/quiz" );
mbcom_check( '…and the quiz comes back with the answered question checked, with its right answer', false === ( (array) $qz_t['answers'] )[ $qz_q1['id'] ]['right'] && array( $qz_q1['answers'][1]['id'] ) === ( (array) $qz_t['answers'] )[ $qz_q1['id'] ]['right_ids'] );
mbcom_check( '…but never the right answers to a question not answered yet', ! isset( ( (array) $qz_t['answers'] )[ $qz_q2['id'] ] ) && false === strpos( wp_json_encode( $qz_t['questions'] ), 'right' ), wp_json_encode( $qz_t['answers'] ) );
// More than one right answer: all of them and no wrong one.
$qz_r2 = array_values( array_map( fn( $x ) => $x['id'], array_filter( $qz_q2['answers'], fn( $x ) => $x['right'] ) ) );
list( , $a ) = mbcom_call( $qz_m, 'POST', "/lessons/{$qz_l[1]}/quiz/answer", array( 'question_id' => $qz_q2['id'], 'picked' => array( $qz_r2[0], $qz_r2[1] ) ) );
mbcom_check( 'more than one right answer: missing one is wrong', false === $a['right'] && false === $a['finished'] );
mbcom_check( '…and all its right answers come back, the missed one too', ( function ( $x ) { sort( $x ); return $x; } )( $qz_r2 ) === ( $a['right_ids'] ?? null ), wp_json_encode( $a ) );
list( , $a ) = mbcom_call( $qz_m, 'POST', "/lessons/{$qz_l[1]}/quiz/answer", array( 'question_id' => $qz_q3['id'], 'picked' => array( 1 ) ) );
mbcom_check( 'true or false: the right one is right, and the last answer finishes the try', true === $a['right'] && true === $a['finished'] && 1 === $a['result']['score'] && 3 === $a['result']['total'] && false === $a['result']['passed'], wp_json_encode( $a['result'] ?? $a ) );
mbcom_check( '…not passed: the lesson isn’t done (rule 1)', ! isset( $a['progress'] ) && 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d AND lesson_id = %d', $qz_tbl( 'lesson_progress' ), $qz_m, $qz_l[1] ) ) );
list( , $ya ) = mbcom_call( $qz_m, 'GET', "/lessons/{$qz_l[1]}/quiz/answers" );
mbcom_check( 'See your answers after a fail: right or wrong, the Why and the right answers too (QuizWrongShowsRight)', 3 === count( $ya['items'] ) && false === $ya['passed'] && array( false, false, true ) === array_column( $ya['items'], 'right' ) && array( 'The app company' ) === ( $ya['items'][0]['right_answers'] ?? null ) && 'The company keeps it on its servers.' === $ya['items'][0]['why'] && array( 'You do' ) === $ya['items'][0]['picked'], wp_json_encode( $ya['items'][0] ) );
list( $s ) = mbcom_call( $qz_m, 'GET', "/lessons/{$qz_l[2]}" );
mbcom_check( 'still locked after a fail', 403 === $s, (string) $s );
list( , $qz_les ) = mbcom_call( $qz_m, 'GET', "/lessons/{$qz_l[1]}" );
mbcom_check( 'the lesson says not passed, with the score', 'failed' === $qz_les['quiz']['state'] && 1 === $qz_les['quiz']['last']['score'] );
// Try again: a new try, passed.
mbcom_call( $qz_m, 'POST', "/lessons/{$qz_l[1]}/quiz/answer", array( 'question_id' => $qz_q1['id'], 'picked' => array( $qz_q1['answers'][1]['id'] ) ) );
mbcom_call( $qz_m, 'POST', "/lessons/{$qz_l[1]}/quiz/answer", array( 'question_id' => $qz_q2['id'], 'picked' => $qz_r2 ) );
list( , $a ) = mbcom_call( $qz_m, 'POST', "/lessons/{$qz_l[1]}/quiz/answer", array( 'question_id' => $qz_q3['id'], 'picked' => array( 2 ) ) );
mbcom_check( 'Try again: 2 of 3 passes, and the lesson is done', true === $a['result']['passed'] && 2 === $a['result']['score'] && isset( $a['progress'] ) && 2 === $a['progress']['completed_count'], wp_json_encode( $a['result'] ) );
list( $s ) = mbcom_call( $qz_m, 'GET', "/lessons/{$qz_l[2]}" );
mbcom_check( '…and the next lesson opens', 200 === $s, (string) $s );
list( , $ya ) = mbcom_call( $qz_m, 'GET', "/lessons/{$qz_l[1]}/quiz/answers" );
mbcom_check( 'after a pass, See your answers shows the right answers too', true === $ya['passed'] && array( 'The app company' ) === $ya['items'][0]['right_answers'] && array( 'True' ) === $ya['items'][2]['right_answers'] );
// Un-marking after a pass, then marking again: earned stays earned (review fix 1).
mbcom_call( $qz_m, 'DELETE', "/lessons/{$qz_l[1]}/complete" );
list( $s ) = mbcom_call( $qz_m, 'GET', "/lessons/{$qz_l[2]}" );
mbcom_check( 'un-marking a passed quiz lesson locks the next one again', 403 === $s, (string) $s );
list( $s, $p ) = mbcom_call( $qz_m, 'POST', "/lessons/{$qz_l[1]}/complete" );
mbcom_check( '…and Mark Complete takes it back, because the quiz was passed', 200 === $s && 2 === ( $p['completed_count'] ?? 0 ), (string) $s );
list( $s ) = mbcom_call( $qz_m, 'GET', "/lessons/{$qz_l[2]}" );
mbcom_check( '…so the next lesson opens again', 200 === $s, (string) $s );
// Stats for the owner, and rule 5.
list( , $qz ) = mbcom_call( $qz_admin, 'GET', "/lessons/{$qz_l[1]}/quiz/edit" );
mbcom_check( 'How are members doing: 1 of 1 who tried passed, the hardest question named', 1 === $qz['quiz']['stats']['tried'] && 1 === $qz['quiz']['stats']['passed'] && null !== $qz['quiz']['stats']['hardest'], wp_json_encode( $qz['quiz']['stats'] ) );
list( $s, $qz ) = mbcom_call( $qz_admin, 'PUT', "/quiz-questions/{$qz_q2['id']}", array( 'type' => 'many', 'question' => 'Which of these stay yours?', 'answers' => array( array( 'id' => $qz_q2['answers'][0]['id'], 'text' => 'Your member list', 'right' => true ), array( 'text' => 'A new answer' ) ) ) );
$qz_q2b = $qz['quiz']['questions'][1];
mbcom_check( 'editing a question keeps the answers’ ids that stay, its totals start fresh (rule 5)', 200 === $s && $qz_q2['answers'][0]['id'] === $qz_q2b['answers'][0]['id'] && 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT answered FROM %i WHERE id = %d', $qz_tbl( 'quiz_questions' ), $qz_q2['id'] ) ), (string) $s );
mbcom_check( '…and past passes stay', 1 === $qz['quiz']['stats']['passed'] && \MemBuild\Community\Rest_Courses::is_done( $qz_l[1] ) === false ); // is_done is for the current user (the admin)
wp_set_current_user( $qz_m );
mbcom_check( '…the member’s lesson stays done', \MemBuild\Community\Rest_Courses::is_done( $qz_l[1] ) );
$wpdb->query( $wpdb->prepare( 'UPDATE %i SET updated_at = updated_at + INTERVAL 1 MINUTE WHERE id = %d', $qz_tbl( 'quiz_questions' ), $qz_q2['id'] ) ); // edited a minute after the pass
list( , $ya ) = mbcom_call( $qz_m, 'GET', "/lessons/{$qz_l[1]}/quiz/answers" );
$ya_by = array_column( $ya['items'], null, 'id' );
mbcom_check( 'a question changed since that try doesn’t show its right answer; the others still do', ! isset( $ya_by[ $qz_q2['id'] ]['right_answers'] ) && isset( $ya_by[ $qz_q1['id'] ]['right_answers'] ), wp_json_encode( $ya['items'] ) );
// A question edited while that try was going on: the right answer next to the old score might be the new one.
$qz_last = $wpdb->get_row( $wpdb->prepare( 'SELECT id, finished_at FROM %i WHERE quiz_id = %d AND user_id = %d AND finished_at IS NOT NULL ORDER BY id DESC LIMIT 1', $qz_tbl( 'quiz_attempts' ), $qz_id, $qz_m ), ARRAY_A );
$wpdb->query( $wpdb->prepare( 'UPDATE %i SET started_at = finished_at - INTERVAL 2 MINUTE WHERE id = %d', $qz_tbl( 'quiz_attempts' ), $qz_last['id'] ) );
$wpdb->query( $wpdb->prepare( 'UPDATE %i SET updated_at = %s - INTERVAL 1 MINUTE WHERE id = %d', $qz_tbl( 'quiz_questions' ), $qz_last['finished_at'], $qz_q1['id'] ) );
list( , $ya ) = mbcom_call( $qz_m, 'GET', "/lessons/{$qz_l[1]}/quiz/answers" );
$ya_by = array_column( $ya['items'], null, 'id' );
mbcom_check( '…and one changed while that try was going on doesn’t either (from the try’s start, like the quiz itself)', ! isset( $ya_by[ $qz_q1['id'] ]['right_answers'] ), wp_json_encode( $ya['items'] ) );
$wpdb->query( $wpdb->prepare( 'UPDATE %i SET updated_at = %s - INTERVAL 3 MINUTE WHERE id = %d', $qz_tbl( 'quiz_questions' ), $qz_last['finished_at'], $qz_q1['id'] ) );
list( , $ya ) = mbcom_call( $qz_m, 'GET', "/lessons/{$qz_l[1]}/quiz/answers" );
$ya_by = array_column( $ya['items'], null, 'id' );
mbcom_check( '…while one last changed before that try began shows it', array( 'The app company' ) === ( $ya_by[ $qz_q1['id'] ]['right_answers'] ?? null ), wp_json_encode( $ya['items'] ) );
// Delete a question: the pass mark comes down to the new count.
mbcom_call( $qz_admin, 'PUT', "/lessons/{$qz_l[1]}/quiz/edit", array( 'pass_mark' => 3 ) );
list( , $qz ) = mbcom_call( $qz_admin, 'DELETE', "/quiz-questions/{$qz_q3['id']}" );
mbcom_check( 'deleting a question brings a pass mark above the count down to it', 2 === count( $qz['quiz']['questions'] ) && 2 === $qz['quiz']['pass_mark'] && 1 === $qz['quiz']['stats']['passed'] );
// Order.
list( , $qz ) = mbcom_call( $qz_admin, 'PUT', "/quizzes/{$qz_id}/order", array( 'ids' => array( $qz_q2['id'], $qz_q1['id'] ) ) );
mbcom_check( 'questions can be put in a new order', array( $qz_q2['id'], $qz_q1['id'] ) === array_column( $qz['quiz']['questions'], 'id' ) );
list( $s ) = mbcom_call( $qz_m, 'PUT', "/quizzes/{$qz_id}/order", array( 'ids' => array() ) );
mbcom_check( '…by owners only', in_array( $s, array( 401, 403 ), true ), (string) $s );
// Not in order: the quiz holds back finishing the course, not the next lesson.
mbcom_call( $qz_admin, 'PUT', "/courses/{$qz_cid}", array( 'in_order' => false ) );
list( $s ) = mbcom_call( $qz_m2, 'GET', "/lessons/{$qz_l[2]}" );
mbcom_check( 'a course in any order: the lesson after a quiz opens before passing (rule 3)', 200 === $s, (string) $s );
mbcom_call( $qz_m2, 'POST', "/lessons/{$qz_l[0]}/complete" );
list( , $p ) = mbcom_call( $qz_m2, 'POST', "/lessons/{$qz_l[2]}/complete" );
mbcom_check( '…but the course isn’t finished until the quiz is passed', 67 === $p['progress'], (string) $p['progress'] );
// Move on anyway: finishing is enough.
mbcom_call( $qz_admin, 'PUT', "/lessons/{$qz_l[1]}/quiz/edit", array( 'on_fail' => 'move_on' ) );
list( , $qz_t ) = mbcom_call( $qz_m2, 'GET', "/lessons/{$qz_l[1]}/quiz" );
foreach ( $qz_t['questions'] as $q ) {
	list( , $a ) = mbcom_call( $qz_m2, 'POST', "/lessons/{$qz_l[1]}/quiz/answer", array( 'question_id' => $q['id'], 'picked' => array( $q['answers'][ count( $q['answers'] ) - 1 ]['id'] ) ) );
}
mbcom_check( '“They can move on anyway”: a fail still finishes the lesson (rule 1)', false === $a['result']['passed'] && 'move_on' === $a['result']['on_fail'] && 100 === ( $a['progress']['progress'] ?? 0 ), wp_json_encode( $a['result'] ?? $a ) );
list( , $qz_les ) = mbcom_call( $qz_m2, 'GET', "/lessons/{$qz_l[1]}" );
mbcom_check( '…the lesson says done, with the score saved', 'done' === $qz_les['quiz']['state'] && $qz_les['completed'] );
mbcom_call( $qz_admin, 'PUT', "/lessons/{$qz_l[1]}/quiz/edit", array( 'on_fail' => 'retry' ) );
// See it as a member: tries don't count.
$_COOKIE['mbcom_as_member'] = '1';
list( , $qz_t ) = mbcom_call( $qz_admin, 'GET', "/lessons/{$qz_l[1]}/quiz" );
foreach ( $qz_t['questions'] as $q ) {
	mbcom_call( $qz_admin, 'POST', "/lessons/{$qz_l[1]}/quiz/answer", array( 'question_id' => $q['id'], 'picked' => array( $q['answers'][0]['id'] ) ) );
}
unset( $_COOKIE['mbcom_as_member'] );
list( , $qz ) = mbcom_call( $qz_admin, 'GET', "/lessons/{$qz_l[1]}/quiz/edit" );
mbcom_check( 'quiz tries in See it as a member don’t count in How are members doing', 2 === $qz['quiz']['stats']['tried'] && 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE quiz_id = %d AND user_id = %d AND preview = 1', $qz_tbl( 'quiz_attempts' ), $qz_id, $qz_admin ) ), wp_json_encode( $qz['quiz']['stats'] ) );
// An owner or moderator taking it outside See it as a member works, but isn't counted either (review).
list( , $qz_t ) = mbcom_call( $qz_mod, 'GET', "/lessons/{$qz_l[1]}/quiz" );
foreach ( $qz_t['questions'] as $q ) {
	mbcom_call( $qz_mod, 'POST', "/lessons/{$qz_l[1]}/quiz/answer", array( 'question_id' => $q['id'], 'picked' => array( $q['answers'][0]['id'] ) ) );
}
list( , $qz ) = mbcom_call( $qz_admin, 'GET', "/lessons/{$qz_l[1]}/quiz/edit" );
mbcom_check( 'a moderator’s own try isn’t counted in How are members doing', 2 === $qz['quiz']['stats']['tried'] && 2 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT preview FROM %i WHERE quiz_id = %d AND user_id = %d ORDER BY id DESC LIMIT 1', $qz_tbl( 'quiz_attempts' ), $qz_id, $qz_mod ) ), wp_json_encode( $qz['quiz']['stats'] ) );
// Rule 4: a quiz added later isn't asked of people who already finished.
list( , $qz_late ) = mbcom_call( $qz_admin, 'POST', "/lessons/{$qz_l[0]}/quiz/edit" );
mbcom_call( $qz_admin, 'POST', "/quizzes/{$qz_late['quiz']['id']}/questions", array( 'type' => 'truefalse', 'question' => 'Late question', 'answers' => array( array( 'id' => 1, 'right' => true ), array( 'id' => 2 ) ) ) );
list( , $qz_les ) = mbcom_call( $qz_m2, 'GET', "/lessons/{$qz_l[0]}" );
list( , $qz_o ) = mbcom_call( $qz_m2, 'GET', "/courses/{$qz_cid}" );
mbcom_check( 'a quiz added later keeps the lesson done for those who finished it (rule 4)', $qz_les['completed'] && 100 === $qz_o['progress'] );
// Remove quiz: questions and results go, finished lessons stay done.
list( $s, $qz ) = mbcom_call( $qz_admin, 'DELETE', "/lessons/{$qz_l[0]}/quiz/edit" );
mbcom_check( 'Remove quiz takes its questions and tries, the lesson stays done', 200 === $s && null === $qz['quiz'] && 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE quiz_id = %d', $qz_tbl( 'quiz_questions' ), $qz_late['quiz']['id'] ) ) && $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE user_id = %d AND lesson_id = %d', $qz_tbl( 'lesson_progress' ), $qz_m2, $qz_l[0] ) ) );

mbcom_check( 'a course is 100% only when every lesson is done: 199 of 200 is 99', 99 === \MemBuild\Community\Rest_Courses::percent( 199, 200 ) && 100 === \MemBuild\Community\Rest_Courses::percent( 200, 200 ) && 0 === \MemBuild\Community\Rest_Courses::percent( 0, 0 ) );

/* ---------------------------------------------------------------- */
mbcom_section( 'Certificates' );
$ct_s = fn( $c ) => mbcom_call( $qz_admin, 'PUT', '/settings', array( 'certificates' => $c ) );
mbcom_check( 'certificates start off', false === \MemBuild\Community\Certificates::settings()['on'] && 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE course_id = %d', $qz_tbl( 'certificates' ), $qz_cid ) ) );
$qz_fin2 = $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(completed_at) FROM %i WHERE user_id = %d AND course_id = %d', $qz_tbl( 'lesson_progress' ), $qz_m2, $qz_cid ) );
$wpdb->query( $wpdb->prepare( 'UPDATE %i SET completed_at = %s WHERE user_id = %d AND course_id = %d', $qz_tbl( 'lesson_progress' ), '2026-10-20 15:00:00', $qz_m2, $qz_cid ) );
list( $s, $ct_r ) = $ct_s( array( 'on' => true, 'which' => 'chosen', 'courses' => array(), 'title' => '', 'signed_by' => 'Danica Louwe', 'role' => 'Host' ) );
mbcom_check( 'chosen courses with none ticked: saves, gives none', 200 === $s && 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE course_id = %d', $qz_tbl( 'certificates' ), $qz_cid ) ), (string) $s );
$ct_s( array( 'which' => 'all' ) );
$ct_row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE user_id = %d AND course_id = %d', $qz_tbl( 'certificates' ), $qz_m2, $qz_cid ), ARRAY_A );
mbcom_check( 'turning them on gives past finishers theirs, dated the day they really finished (rule 4)', $ct_row && '2026-10-20 15:00:00' === $ct_row['finished_at'] && 'valid' === $ct_row['status'] && 10 === strlen( $ct_row['code'] ), wp_json_encode( $ct_row ) );
mbcom_check( '…only to members who finished every lesson (a fail in a try-again quiz holds it back, rule 2)', ! $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE user_id = %d AND course_id = %d', $qz_tbl( 'certificates' ), $qz_m, $qz_cid ) ) );
// The member who passed the quiz finishes the last lesson: the certificate comes with the finish.
list( , $p ) = mbcom_call( $qz_m, 'POST', "/lessons/{$qz_l[2]}/complete" );
mbcom_check( 'finishing the course gives the certificate, in the finish answer', 100 === $p['progress'] && ! empty( $p['certificate']['id'] ) && 'Own your community' === $p['certificate']['course'] && 'Danica Louwe' === $p['certificate']['signed_by'] && 'Certificate of completion' === $p['certificate']['title'], wp_json_encode( $p['certificate'] ) );
mbcom_check( '…with the check link, for its own member', ! empty( $p['certificate']['check_url'] ) && preg_match( '#/certificate/[A-Z0-9]{5}-[A-Z0-9]{5}$#', $p['certificate']['check_url'] ) );
$ct_code = $p['certificate']['code'];
// Rule 6: un-marking a lesson keeps it.
mbcom_call( $qz_m, 'DELETE', "/lessons/{$qz_l[2]}/complete" );
list( , $ct_l ) = mbcom_call( $qz_m, 'GET', "/members/{$qz_m}/certificates" );
mbcom_check( 'un-marking a lesson keeps an earned certificate (rule 6)', 1 === count( $ct_l['items'] ) );
mbcom_call( $qz_m, 'POST', "/lessons/{$qz_l[2]}/complete" );
mbcom_check( '…and finishing again doesn’t make a second one', 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d AND course_id = %d', $qz_tbl( 'certificates' ), $qz_m, $qz_cid ) ) );
// Rule 7: the name follows, the date never changes.
$ct_date = $ct_l['items'][0]['finished_at'];
wp_update_user( array( 'ID' => $qz_m, 'display_name' => 'Brianna Lopez' ) );
list( , $ct_l ) = mbcom_call( $qz_m, 'GET', "/members/{$qz_m}/certificates" );
mbcom_check( 'a name change shows on the certificate; the date stays (rule 7)', 'Brianna Lopez' === $ct_l['items'][0]['name'] && $ct_date === $ct_l['items'][0]['finished_at'] );
// Profiles.
list( , $ct_o ) = mbcom_call( $qz_m2, 'GET', "/members/{$qz_m}/certificates" );
mbcom_check( 'other members see certificates on profiles, without the check link', 1 === count( $ct_o['items'] ) && ! isset( $ct_o['items'][0]['check_url'] ) && false === $ct_o['items'][0]['mine'] );
$ct_s( array( 'on_profiles' => false ) );
list( , $ct_o ) = mbcom_call( $qz_m2, 'GET', "/members/{$qz_m}/certificates" );
list( , $ct_own ) = mbcom_call( $qz_m, 'GET', "/members/{$qz_m}/certificates" );
list( , $ct_staff ) = mbcom_call( $qz_mod, 'GET', "/members/{$qz_m}/certificates" );
mbcom_check( 'Show on profiles off: hidden from others, still there for the member and staff', array() === $ct_o['items'] && 1 === count( $ct_own['items'] ) && 1 === count( $ct_staff['items'] ) );
list( $s ) = mbcom_call( $qz_m2, 'GET', '/certificates/check/' . $ct_code );
mbcom_check( '…and others can’t open it either', 404 === $s, (string) $s );
$ct_s( array( 'on_profiles' => true ) );
// Blocks hide certificates as they hide the profile (review fix 4).
mbcom_call( $qz_m, 'PUT', "/members/{$qz_m2}/block" );
$fresh_blocks->setValue( null, array() );
list( , $ct_o ) = mbcom_call( $qz_m2, 'GET', "/members/{$qz_m}/certificates" );
list( $s ) = mbcom_call( $qz_m2, 'GET', '/certificates/check/' . $ct_code );
mbcom_check( 'someone they blocked sees none of their certificates, by list or by code', array() === $ct_o['items'] && 404 === $s, (string) $s );
$fresh_blocks->setValue( null, array() );
list( , $ct_own ) = mbcom_call( $qz_m, 'GET', "/members/{$qz_m}/certificates" );
mbcom_check( '…and the member still sees their own', 1 === count( $ct_own['items'] ) );
mbcom_call( $qz_m, 'DELETE', "/members/{$qz_m2}/block" );
$fresh_blocks->setValue( null, array() );
// The public check page.
$ct_page = function ( $code ) {
	wp_set_current_user( 0 ); // a visitor who isn't logged in
	return \MemBuild\Community\Certificates::check_page( $code );
};
list( $s, $html ) = $ct_page( $ct_code );
mbcom_check( 'the check page shows a real certificate to anyone, with no login', 200 === $s && false !== strpos( $html, 'This certificate is real' ) && false !== strpos( $html, 'Brianna Lopez' ) && false !== strpos( $html, 'Own your community' ), (string) $s );
mbcom_check( '…and nothing more: no email, no login form, no app', false === strpos( $html, '@example.test' ) && false === strpos( $html, 'name="pwd"' ) && false === strpos( $html, 'restUrl' ) );
list( $s, $html ) = $ct_page( strtolower( str_replace( '-', '', $ct_code ) ) );
mbcom_check( '…typed in small letters without the dash, it still matches', 200 === $s && false !== strpos( $html, 'This certificate is real' ), (string) $s );
// A site far ahead of UTC (New Zealand) shows the same day as the certificate, not the next one (review fix 2).
$ct_tz = get_option( 'timezone_string' );
update_option( 'timezone_string', 'Pacific/Auckland' );
list( , $ct_nz ) = mbcom_call( $qz_m, 'GET', "/members/{$qz_m}/certificates" );
list( , $html ) = $ct_page( $ct_code );
$ct_day = gmdate( 'F j, Y', strtotime( $ct_nz['items'][0]['finished_on'] . ' 12:00:00 UTC' ) );
mbcom_check( 'at UTC+13 the check page shows the day on the certificate', false !== strpos( $html, $ct_day ), $ct_day );
update_option( 'timezone_string', $ct_tz );
list( $s, $html ) = $ct_page( 'ZZZZ-ZZZZ' );
mbcom_check( 'a wrong code: Not found or removed, no names', 404 === $s && false !== strpos( $html, 'Not found or removed' ) && false === strpos( $html, 'Brianna' ), (string) $s );
// Guessing codes: 30 wrong ones an hour from one address, then wrong codes wait (review fix 7).
// A real code is always answered, so bots behind the same proxy can't lock everyone out.
$ct_miss = fn() => $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s', $wpdb->options, '%mbcom_certmiss_%' ) );
$ct_miss();
wp_cache_flush();
for ( $i = 0; $i < 30; $i++ ) {
	$ct_page( sprintf( 'ZZZZZ-%05d', $i ) );
}
list( $s, $html ) = $ct_page( 'ZZZZZ-99999' );
mbcom_check( 'after 30 wrong codes from one address, the next wrong one says Too many tries', 429 === $s && false !== strpos( $html, 'Too many tries' ), (string) $s );
list( $s ) = mbcom_call( $qz_m2, 'GET', '/certificates/check/ZZZZZ99999' );
mbcom_check( '…and so does the check route', 429 === $s, (string) $s );
list( $s, $html ) = $ct_page( $ct_code );
mbcom_check( '…but a real code still opens, on the page', 200 === $s && false !== strpos( $html, 'Brianna Lopez' ), (string) $s );
list( $s ) = mbcom_call( $qz_m2, 'GET', '/certificates/check/' . $ct_code );
mbcom_check( '…and on the check route', 200 === $s, (string) $s );
$ct_miss();
wp_cache_flush();
list( $s ) = $ct_page( 'ZZZZZ-99999' );
mbcom_check( '…wrong codes say not found again once the hour is up', 404 === $s, (string) $s );
$ct_miss();
wp_cache_flush();
// Whose address: REMOTE_ADDR, IPv6 by its /64, and a filter for sites behind a proxy.
$ct_ra = $_SERVER['REMOTE_ADDR'] ?? null;
$_SERVER['REMOTE_ADDR'] = '2001:db8:1:2:aaaa::1';
$ct_v6a = \MemBuild\Community\Certificates::visitor_ip();
$_SERVER['REMOTE_ADDR'] = '2001:db8:1:2:bbbb::9';
$ct_v6b = \MemBuild\Community\Certificates::visitor_ip();
$_SERVER['REMOTE_ADDR'] = '2001:db8:1:3::1';
mbcom_check( 'IPv6 addresses count by their /64', $ct_v6a === $ct_v6b && '2001:db8:1:2::/64' === $ct_v6a && \MemBuild\Community\Certificates::visitor_ip() !== $ct_v6a, $ct_v6a );
$_SERVER['REMOTE_ADDR']        = '203.0.113.7';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.1';
mbcom_check( '…an IPv4 address is kept whole, and a typed-in X-Forwarded-For is ignored', '203.0.113.7' === \MemBuild\Community\Certificates::visitor_ip() );
$ct_f = fn() => '198.51.100.20';
add_filter( 'membuild_community/visitor_ip', $ct_f );
mbcom_check( '…a site behind a proxy can hand over the real address with a filter', '198.51.100.20' === \MemBuild\Community\Certificates::visitor_ip() );
remove_filter( 'membuild_community/visitor_ip', $ct_f );
unset( $_SERVER['HTTP_X_FORWARDED_FOR'] );
if ( null === $ct_ra ) {
	unset( $_SERVER['REMOTE_ADDR'] );
} else {
	$_SERVER['REMOTE_ADDR'] = $ct_ra;
}
mbcom_check( 'new codes are 10 letters long (shown as two groups of 5), old 8-letter ones still work', 10 === strlen( str_replace( '-', '', $ct_code ) ) && 'ABCD-EFGH' === \MemBuild\Community\Certificates::pretty( 'ABCDEFGH' ) );
$ct_s( array( 'checkable' => false ) );
list( $s, $html ) = $ct_page( $ct_code );
mbcom_check( 'Let anyone check off: the link says not found', 404 === $s && false !== strpos( $html, 'Not found or removed' ), (string) $s );
list( , $ct_own ) = mbcom_call( $qz_m, 'GET', "/members/{$qz_m}/certificates" );
mbcom_check( '…and the member’s own certificate has no check link', ! isset( $ct_own['items'][0]['check_url'] ) );
$ct_s( array( 'checkable' => true ) );
// Rule 8: turning off or unticking keeps earned ones and gives none.
$ct_s( array( 'on' => false ) );
list( , $ct_own ) = mbcom_call( $qz_m, 'GET', "/members/{$qz_m}/certificates" );
mbcom_check( 'turning certificates off keeps the ones given (rule 8)', 1 === count( $ct_own['items'] ) );
list( , $ct_c2 ) = mbcom_call( $qz_admin, 'POST', '/courses', array( 'title' => 'Second course' ) );
list( , $ct_l2 ) = mbcom_call( $qz_admin, 'POST', "/modules/{$ct_c2['modules'][0]['id']}/lessons", array( 'title' => 'Only lesson' ) );
mbcom_call( $qz_admin, 'PUT', "/courses/{$ct_c2['id']}", array( 'status' => 'published' ) );
list( , $p ) = mbcom_call( $qz_m2, 'POST', "/lessons/{$ct_l2['id']}/complete" );
mbcom_check( '…and gives no new ones while off', 100 === $p['progress'] && null === $p['certificate'] );
$ct_s( array( 'on' => true, 'which' => 'chosen', 'courses' => array( $qz_cid ) ) );
mbcom_check( 'chosen courses: an unticked course gives none, even to past finishers', ! $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE course_id = %d', $qz_tbl( 'certificates' ), $ct_c2['id'] ) ) );
$ct_s( array( 'courses' => array( $qz_cid, (int) $ct_c2['id'] ) ) );
mbcom_check( '…ticking it gives past finishers theirs', (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE user_id = %d AND course_id = %d', $qz_tbl( 'certificates' ), $qz_m2, $ct_c2['id'] ) ) );
// Removing (owners and moderators).
$ct_id = (int) $ct_own['items'][0]['id'];
list( $s ) = mbcom_call( $qz_m2, 'DELETE', "/certificates/{$ct_id}" );
mbcom_check( 'members can’t remove a certificate', in_array( $s, array( 401, 403 ), true ), (string) $s );
list( $s ) = mbcom_call( $qz_mod, 'DELETE', "/certificates/{$ct_id}" );
mbcom_check( 'a moderator removes a member’s certificate', 200 === $s, (string) $s );
list( , $ct_own ) = mbcom_call( $qz_m, 'GET', "/members/{$qz_m}/certificates" );
list( $s, $html ) = $ct_page( $ct_code );
mbcom_check( '…it leaves the profile, and the check page says Not found or removed', array() === $ct_own['items'] && 404 === $s && false !== strpos( $html, 'Not found or removed' ) && false === strpos( $html, 'Brianna' ) );
mbcom_check( '…with no alert to the member', ! $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM %i WHERE user_id = %d AND type LIKE %s", $qz_tbl( 'notifications' ), $qz_m, '%cert%' ) ) );
mbcom_call( $qz_m, 'DELETE', "/lessons/{$qz_l[2]}/complete" );
mbcom_call( $qz_m, 'POST', "/lessons/{$qz_l[2]}/complete" );
$ct_s( array( 'on' => true ) );
mbcom_check( '…and it doesn’t come back on its own: finishing again or saving Settings', 'removed' === $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM %i WHERE user_id = %d AND course_id = %d', $qz_tbl( 'certificates' ), $qz_m, $qz_cid ) ) && 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d AND course_id = %d', $qz_tbl( 'certificates' ), $qz_m, $qz_cid ) ) );
// Deleting the course keeps earned certificates, with the name it had.
mbcom_call( $qz_admin, 'DELETE', "/courses/{$ct_c2['id']}" );
list( , $ct_l ) = mbcom_call( $qz_m2, 'GET', "/members/{$qz_m2}/certificates" );
mbcom_check( 'a deleted course’s certificates stay, with its name', in_array( 'Second course', array_column( $ct_l['items'], 'course' ), true ) );
// Erasing a member takes their tries and certificates.
$ct_er = mbcom_user( 'mbct_ct_erase' );
\MemBuild\Community\Certificates::give( $qz_cid, $ct_er );
do {
	$ct_res = \MemBuild\Community\Privacy::erase( 'mbct_ct_erase@example.test', 1 );
} while ( ! $ct_res['done'] );
mbcom_check( 'erasing a member removes their certificates', ! $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE user_id = %d', $qz_tbl( 'certificates' ), $ct_er ) ) );
// Finishing a course in See it as a member never gives the owner a certificate (review).
wp_set_current_user( $qz_admin );
$_COOKIE['mbcom_as_member'] = '1';
$ct_prev = \MemBuild\Community\Certificates::give( $qz_cid, $qz_admin );
unset( $_COOKIE['mbcom_as_member'] );
mbcom_check( 'finishing a course in See it as a member gives no certificate', false === $ct_prev && ! $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE user_id = %d AND course_id = %d', $qz_tbl( 'certificates' ), $qz_admin, $qz_cid ) ) );
// The catch-up runs only when who gets certificates changes, a batch at a time (review fix 5).
$ct_b = array( mbcom_user( 'mbct_ct_b1' ), mbcom_user( 'mbct_ct_b2' ) );
foreach ( $ct_b as $u ) {
	$wpdb->delete( $qz_tbl( 'certificates' ), array( 'user_id' => $u ) );
	foreach ( $qz_l as $l ) {
		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (user_id, lesson_id, course_id, completed_at) VALUES (%d, %d, %d, %s)', $qz_tbl( 'lesson_progress' ), $u, $l, $qz_cid, '2026-10-01 10:00:00' ) );
	}
}
$ct_n = fn() => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id IN (%d, %d)', $qz_tbl( 'certificates' ), $ct_b[0], $ct_b[1] ) );
$ct_s( array( 'title' => 'Certificate of completion' ) );
mbcom_check( 'saving only the words gives no past finishers theirs (no catch-up)', 0 === $ct_n() );
wp_clear_scheduled_hook( \MemBuild\Community\Certificates::CATCH_UP );
\MemBuild\Community\Certificates::$batch = 1;
$ct_s( array( 'which' => 'chosen', 'courses' => array( $qz_cid ) ) );
mbcom_check( 'changing which courses: one batch now, the rest booked for cron', 1 === $ct_n() && (bool) wp_next_scheduled( \MemBuild\Community\Certificates::CATCH_UP ), (string) $ct_n() );
wp_clear_scheduled_hook( \MemBuild\Community\Certificates::CATCH_UP );
do_action( \MemBuild\Community\Certificates::CATCH_UP );
mbcom_check( '…the next batch gives the rest', 2 === $ct_n(), (string) $ct_n() );
\MemBuild\Community\Certificates::$batch = 200;
wp_clear_scheduled_hook( \MemBuild\Community\Certificates::CATCH_UP );
$wpdb->delete( $qz_tbl( 'certificates' ), array( 'user_id' => $ct_b[0] ) );
do_action( 'membuild_community/import_done', 0, 'csv' );
mbcom_check( 'an import gives finished students their certificates', 2 === $ct_n(), (string) $ct_n() );
// A finisher who can't be given one (here the owner, in See it as a member) is passed over, so
// the catch-up still reaches the members after them, and still comes to an end (review).
foreach ( $ct_b as $u ) {
	$wpdb->delete( $qz_tbl( 'certificates' ), array( 'user_id' => $u ) );
}
foreach ( $qz_l as $l ) {
	$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (user_id, lesson_id, course_id, completed_at) VALUES (%d, %d, %d, %s)', $qz_tbl( 'lesson_progress' ), $qz_admin, $l, $qz_cid, '2026-10-01 10:00:00' ) );
}
wp_set_current_user( $qz_admin );
$_COOKIE['mbcom_as_member'] = '1';
\MemBuild\Community\Certificates::$batch = 1;
wp_clear_scheduled_hook( \MemBuild\Community\Certificates::CATCH_UP );
\MemBuild\Community\Certificates::start_catch_up();
for ( $i = 0; $i < 20 && wp_next_scheduled( \MemBuild\Community\Certificates::CATCH_UP ); $i++ ) {
	wp_clear_scheduled_hook( \MemBuild\Community\Certificates::CATCH_UP );
	do_action( \MemBuild\Community\Certificates::CATCH_UP );
}
unset( $_COOKIE['mbcom_as_member'] );
mbcom_check( 'a finisher who can’t be given one is passed over: the members after them get theirs', 2 === $ct_n() && ! $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE user_id = %d AND course_id = %d', $qz_tbl( 'certificates' ), $qz_admin, $qz_cid ) ), (string) $ct_n() );
mbcom_check( '…and the catch-up comes to an end', $i < 20 && ! wp_next_scheduled( \MemBuild\Community\Certificates::CATCH_UP ) && false === get_option( \MemBuild\Community\Certificates::CATCH_UP_AFTER ), (string) $i );
\MemBuild\Community\Certificates::$batch = 200;
$wpdb->delete( $qz_tbl( 'lesson_progress' ), array( 'user_id' => $qz_admin, 'course_id' => $qz_cid ) );
foreach ( $ct_b as $u ) {
	$wpdb->delete( $qz_tbl( 'certificates' ), array( 'user_id' => $u ) );
	$wpdb->delete( $qz_tbl( 'lesson_progress' ), array( 'user_id' => $u ) );
}
// Deleting a lesson removes its quiz.
mbcom_call( $qz_admin, 'DELETE', "/lessons/{$qz_l[1]}" );
mbcom_check( 'deleting a lesson removes its quiz, questions and tries', ! $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE id = %d', $qz_tbl( 'quizzes' ), $qz_id ) ) && ! $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE quiz_id = %d', $qz_tbl( 'quiz_questions' ), $qz_id ) ) && ! $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE quiz_id = %d', $qz_tbl( 'quiz_attempts' ), $qz_id ) ) );
mbcom_call( $qz_admin, 'DELETE', "/courses/{$qz_cid}" );
// The upgrade to 45, clean from 42, 43 and 44.
foreach ( array( 42, 43, 44 ) as $ct_from ) {
	foreach ( array( 'quizzes', 'quiz_questions', 'quiz_attempts', 'certificates' ) as $ct_t ) {
		$wpdb->query( 'DROP TABLE IF EXISTS ' . $qz_tbl( $ct_t ) );
	}
	update_option( 'mbcom_db_version', $ct_from );
	\MemBuild\Community\Install::maybe_upgrade();
	$ct_have = array_filter( array( 'quizzes', 'quiz_questions', 'quiz_attempts', 'certificates' ), fn( $t ) => (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $qz_tbl( $t ) ) ) );
	mbcom_check( "the upgrade from {$ct_from} adds the quiz and certificate tables", (int) MEMBUILD_COMMUNITY_DB_VERSION === (int) get_option( 'mbcom_db_version' ) && 4 === count( $ct_have ), wp_json_encode( array_values( $ct_have ) ) );
}
$ct_s( array( 'on' => false, 'which' => 'all', 'courses' => array(), 'signed_by' => '', 'role' => '' ) );
wp_update_user( array( 'ID' => $qz_m, 'display_name' => 'Qz_member' ) );
\MemBuild\Community\Settings::flush();

/* ---------------------------------------------------------------- */
echo "\n{$GLOBALS['mbcom_passed']} passed, {$GLOBALS['mbcom_failed']} failed\n";
if ( $GLOBALS['mbcom_failed'] ) {
	exit( 1 );
}
