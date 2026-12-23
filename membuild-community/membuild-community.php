<?php
/**
 * Plugin Name:       MemBuild - Community
 * Description:       A simple, free community for WordPress: feed, reels, courses and gamification.
 * Plugin URI:        https://github.com/danicalouwe/membuild-community
 * Update URI:        https://github.com/danicalouwe/membuild-community
 * Version:           1.24.11
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Author:            MemBuild
 * Author URI:        https://membuild.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       membuild-community
 * Domain Path:       /languages
 *
 * Copyright (C) 2026 Danica Louwe (MemBuild, https://membuild.com)
 *
 * This program is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by the Free
 * Software Foundation, either version 2 of the License, or (at your option)
 * any later version. It is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the GNU General
 * Public License for more details: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * The GPL asks that copies keep these notices, and that changed copies say
 * what was changed. "MemBuild" is the author's name and brand; the license
 * doesn't cover using it for other products.
 */

defined( 'ABSPATH' ) || exit;

define( 'MEMBUILD_COMMUNITY_VERSION', '1.24.11' );
define( 'MEMBUILD_COMMUNITY_DB_VERSION', '46' ); // 46: communities start in Light (a saved Auto becomes Light); 45: quizzes (quizzes, quiz_questions, quiz_attempts) and certificates; 44: comments keep when they were last edited (comments.edited_at), and a report keeps the words as they were when it was sent (reports.reported_content); 43: tries again if the database refused the resend key; 42: a message keeps its resend key; 41: saved posts and polls; 40: the Coming soon page's waiting list; 39: how a course opens (all at once, from when they join, on a start date) and its start date; 38: points and level rows of deleted accounts removed; 37: a course's lesson order (any order, or one after another); 36: import_map (what each import brought, for Import again and Undo); 35: topics (posts.topic_id and the topics table); 34: a place's phone keeps its country; 33: who can see a place, and its hours by day; 32: a place remembers its time zone; 31: in-person events (place, address, time zone, repeats) and What's new at places
define( 'MEMBUILD_COMMUNITY_FILE', __FILE__ );
define( 'MEMBUILD_COMMUNITY_DIR', plugin_dir_path( __FILE__ ) );
define( 'MEMBUILD_COMMUNITY_URL', plugin_dir_url( __FILE__ ) );
define( 'MEMBUILD_COMMUNITY_REST_NS', 'membuild-community/v1' );

require_once MEMBUILD_COMMUNITY_DIR . 'includes/class-plugin.php';
spl_autoload_register( array( 'MemBuild\Community\Plugin', 'autoload' ) );

MemBuild\Community\Plugin::boot();
