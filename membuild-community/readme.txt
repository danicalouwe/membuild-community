=== MemBuild - Community ===
Contributors: membuild
Tags: community, social network, courses, membership, gamification
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 1.24.11
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A simple, free community for WordPress: a social feed, reels, stories, messages, courses and gamification in one app.

== Description ==

MemBuild - Community gives your WordPress site its own community app at /community: familiar to anyone who uses social media, simple to run, and free, with no fees on your members.

**Feed**

* Posts with photos, video, files, colored backgrounds and feelings
* YouTube and Vimeo links turn into video cards
* Reactions, threaded comments with photos and emoji, shares
* Latest and Popular sorting, and pinned posts
* Edit your own posts

**Reels and stories**

* Vertical videos with a full-screen viewer; they play on hover in the feed
* Stories that disappear after 24 hours, with replies and reactions

**Classroom**

* Courses, modules and lessons, with videos and downloads
* A course overview before you start: what's inside, how long it takes, who teaches it and who's taking it
* Every course card says where you stand: Start, Continue (and which lesson), Completed, or why it's locked; "Continue where you left off" at the top
* In a lesson: module and lesson number, about how long it takes, its files with type and size; Done moves you to the next lesson, a finished video offers the next one, and finishing a course is celebrated
* Discussions under every lesson, posted like on the feed, with a Helpful vote so the best posts rise; a Discussion tab for the whole course with its own search; pins to a lesson or a course; and a Best answer
* A Resources tab with every file in the course
* Progress tracking and drip schedules
* Course access: open to everyone, to members from a level up, or to member groups you manage
* Member groups can follow a WordPress role, so membership and shop plugins that give buyers a role open your courses automatically
* Lesson videos, downloads and photos in private messages are served only to people allowed to see them

**Events**

* A calendar of live calls, Q&As and workshops: Upcoming and Past, in each member's own time zone
* Going and Interested, with who's going; "Add to calendar" for Google, Apple and Outlook, with the join link inside
* A link to Zoom, Google Meet or anything else opens 15 minutes before the start; a YouTube, Vimeo or Twitch live stream plays inside the community, and becomes the replay afterwards
* Reminders the day before and an hour before, in the app and by email, to everyone going or interested
* Every event is also a post, so members discuss it in the feed; events can be for everyone or for one member group

**Places** (optional, off until you switch it on)

* A list and a map of meetup spots, partners with a member perk, and venues
* "Near me", directions in the phone's own maps app, and who in the community goes there
* Admins and moderators add places; members suggest them for review

**GIFs** (optional, with a free GIPHY API key)

* A GIF button in posts, comments and chats, with GIPHY's trending GIFs and search
* GIFs play as light, looping video, only while on screen

**Search**

* One box for members, posts, comments, courses, lessons and places, following the Classroom's access rules; private messages are never searched

**Gamification**

* Points for taking part, nine levels you can name yourself
* Streaks and a leaderboard

**Messages**

* One-on-one and group chats
* Chat windows docked at the bottom of the screen
* Typing indicators, seen receipts, reactions and photos

**Notifications**

* A notification bell with a live count
* Optional email summaries, sent through your server, Resend or any SMTP service

**Members**

* Profiles, a searchable member directory, bios and profile photos

**Moderation**

* Reports, a review queue, and auto-hiding of posts reported by several members
* Muting and banning, and moderator roles

**Signing in**

* The community's own login, forgot-password and reset-password pages, in your colors (you can switch back to the standard WordPress login in Settings)
* Signed-in members who open your home page can land straight in the community; visitors still see your home page
* A menu of shortcuts to your other pages, managed in Appearance → Menus

**Installable app**

* Members can add the community to their phone's home screen and open it full screen

**Settings**

* Name, logo, accent color, address and feature switches
* Who can post or message, and the points for each action

**Your data, in wp-admin**

* Community → Overview: members, activity this week, posts, comments, storage, reports, and a 30-day activity chart
* Tables of members, posts, comments, files and courses, with search, filters and bulk actions
* CSV exports of everything, and support for WordPress's personal-data export and erase tools
* Private messages are only ever counted, never shown to admins, and their text is stored encrypted

**Optional video hosting**

* Bunny Stream for smooth streaming at scale

Everything runs on your own site, in its own database tables. The app is a small, fast single-page app that loads only what each screen needs.

== Installation ==

1. Upload the plugin and activate it.
2. Visit `yoursite.com/community`. Members sign in with their normal WordPress account.
3. As an admin, open **Community → Settings** in wp-admin (or your avatar menu in the app) to set the name, color, features and permissions.
4. Optional: in **Settings → Email**, connect Resend or another SMTP service for reliable email delivery. In **Settings → Video**, connect Bunny Stream for video hosting.

== Frequently Asked Questions ==

= Does it work with my theme? =

Yes. The community runs as its own app at /community and doesn't depend on your theme.

= Who can join? =

Anyone with an account on your site. Use your usual registration or membership plugin to control who gets an account.

= Can I sell access to courses? =

The plugin doesn't take payments, but it works with plugins that do. Create a member group in Settings → Member groups, link it to the WordPress role your membership or shop plugin gives buyers, and pick that group in a course's "Who can open it". Access follows the role, so it ends when the membership does.

= Does it replace the WordPress login page? =

Members get the community's own login and password-reset pages, and log-out returns there. wp-login.php keeps working, and you can switch back to it in Settings if a security or two-factor plugin needs the standard login screen.

= Where are videos stored? =

By default, on your site: videos are compressed in the member's browser before uploading. For larger communities, connect Bunny Stream in Settings → Video, and videos then upload directly to your Bunny account.

= Are emails sent from my server? =

By default yes, through WordPress's mail (or your SMTP plugin, if you have one). Many hosts deliver email slowly or to spam, so the Email settings let you connect Resend or any SMTP service instead.

= Can I see my community's data in wp-admin? =

Yes. Community → Overview shows what's happening, and the Members, Posts, Comments, Files and Courses screens list everything, with exports to CSV. Admins can't read members' private messages; they only see how many there are.

= Are private messages encrypted? =

Yes, at rest. Message text is encrypted before it's saved, with a key kept outside the database (in `wp-content/mbcom-key.php`, or in wp-config.php if you add it there), so a leaked database or backup can't be read. Keep the key file in your backups and move it with the site: without it, messages can't be read. Message text is never put into emails. This is not end-to-end encryption: someone with full control of your server could still read messages.

= What happens to my data if I delete the plugin? =

Nothing, unless you turn on "Delete all community data when the plugin is deleted" in Settings → Data.

== External services ==

The plugin works without any outside service. These are only contacted when you or your members use the feature named.

**YouTube** (when a member posts a YouTube link)
* What is sent: the video link to YouTube's oEmbed endpoint (`https://www.youtube.com/oembed`), from your server, to get the video's public title, channel and thumbnail. This is refreshed every 25 days, as YouTube's terms allow storing it for at most 30 days.
* Playback: videos play in YouTube's privacy-enhanced player (`youtube-nocookie.com`, controlled through `https://www.youtube.com/iframe_api`) only after a member presses play. Thumbnails load from `i.ytimg.com`.
* Terms: https://www.youtube.com/t/terms
* Privacy: https://policies.google.com/privacy

**Vimeo** (when a member posts a Vimeo link)
* What is sent: the video link to Vimeo's oEmbed endpoint (`https://vimeo.com/api/oembed.json`), from your server, to get the title and thumbnail.
* Playback: videos play in Vimeo's player (`player.vimeo.com`) after a member presses play.
* Terms: https://vimeo.com/terms
* Privacy: https://vimeo.com/privacy

**WordPress.org plugin directory** (only when you turn on Two-step login in Settings → Security)
* What is sent: your server asks WordPress.org (`api.wordpress.org`) for the free Two Factor plugin and downloads it from `downloads.wordpress.org`, the same way WordPress installs any plugin. Nothing about your community or members is sent. If Two Factor is already installed, nothing is downloaded.
* Terms and privacy: https://wordpress.org/about/privacy/

**Gravatar** (WordPress's default profile pictures)
* Members without an uploaded photo show their Gravatar, loaded from `secure.gravatar.com`, as in the rest of WordPress.
* Terms: https://wordpress.com/tos/
* Privacy: https://automattic.com/privacy/

**Resend or another SMTP service** (only if you choose it in Settings → Email)
* What is sent: notification emails (the member's email address, name and the email's content) to the mail service you configured.
* Resend terms: https://resend.com/legal/terms-of-service
* Resend privacy: https://resend.com/legal/privacy-policy

**Bunny Stream** (only if you choose it in Settings → Video)
* What is sent: videos that members upload go from their browser directly to your Bunny Stream library (`video.bunnycdn.com`). Your server creates and deletes videos there, and checks their encoding status, using your library's API key.
* Playback: videos stream from your Bunny CDN hostname.
* Terms: https://bunny.net/tos/
* Privacy: https://bunny.net/privacy/

**OpenStreetMap** (only when Places is on, in Settings → Features; it's off by default)
* Map tiles: members' browsers load the map images from `tile.openstreetmap.org` while they look at Places, as on any site with an OpenStreetMap map. The map shows OpenStreetMap's attribution, as their terms require. Change the tile source with the `membuild_community/map_tiles` filter (for example to a paid provider, for a busy community).
* Address lookup: when an admin or member adds a place and presses Find, your server sends the typed address (and nothing else) to OpenStreetMap's Nominatim service (`nominatim.openstreetmap.org`) to find it on the map. Answers are cached for 30 days. Change the service with the `membuild_community/geocode_url` filter.
* Members' own locations are never sent or stored: "Near me" sorts places in the browser.
* Tile usage policy: https://operations.osmfoundation.org/policies/tiles/
* Nominatim usage policy: https://operations.osmfoundation.org/policies/nominatim/
* Privacy: https://osmfoundation.org/wiki/Privacy_Policy

**GIPHY** (only if you paste a GIPHY API key in Community settings → GIFs)
* What is sent: when a member opens the GIF picker, their browser asks GIPHY (`api.giphy.com`) for trending GIFs or for what they type in the search, with your site's GIPHY key. GIFs then load from GIPHY's servers (`media.giphy.com`) for everyone who sees them. Your site stores only the address of a chosen GIF, never a copy.
* Terms: GIPHY’s API terms, linked from https://developers.giphy.com/docs/api/
* Privacy: https://support.giphy.com/hc/en-us/articles/360032872931-GIPHY-Privacy-Policy

**GitHub** (checking for plugin updates)
* What is sent: twice a day your server asks `https://api.github.com/repos/danicalouwe/membuild-community/releases/latest` for the newest version, and downloads its zip from github.com when you update. Nothing about your site is sent. Turn it off with the `membuild_community/github_updates` filter.
* Terms: https://docs.github.com/site-policy/github-terms/github-terms-of-service
* Privacy: https://docs.github.com/site-policy/privacy-policies/github-general-privacy-statement

**MemBuild** (the plugin's authors: a weekly anonymous report, and updates if you ask for them)
* Always, once a week: a random ID made on your site (not its address), the plugin, WordPress and PHP versions, the site's language and whether it's a multisite, sent to `https://tools.membuild.com/api.php`. Our server also notes the country the request comes from (two letters) and keeps no IP address. This is how we count active installs.
* If "Share usage" is on (ticked by default on the card the Community overview shows once, and changeable in Community settings → News from MemBuild): what the community is about and how big it expects to be, which features are on, how sign-up and video are set up, rough counts in ranges ("51-200 members", "11-50 posts"), and the errors caught in the plugin's own code (file, line, a scrubbed message, how often; see Community → Problems), still under the random ID. Never names, email addresses, the site's address, posts, comments, messages or stack traces.
* Only if an admin presses "Keep me updated" (on that card, or in Settings → News from MemBuild): the email address they typed, the site's address and name, and the plugin, WordPress and PHP versions, so we can email about new features. While "Share usage" is also on, the community's exact counts (members, members active in the last 30 days, posts, courses, events, which features are on, the last day a member was active) go with it and are refreshed weekly. Never member names, emails, posts, comments or messages. "Stop" removes the email and everything with it from our server.
* Only when an admin sends a message from Community → Help: the message, its kind (a problem, an idea or kind words), an optional Loom link, up to 3 screenshots, the admin's name and email, the site's name and address, the plugin, WordPress and PHP versions, and a random key made on your site so it can read MemBuild's answers. Screenshots go straight to MemBuild and are never saved on your site. The Help tab then asks our server for this site's messages and answers. If the message was "Problems caught" text, it carries that problem's stack, never the site's addresses in it. This works even where the weekly report is turned off; the `membuild_community/help` filter turns the Help tab's messages off.
* Settings → News from MemBuild shows exactly what is sent, and "Delete this site's data at MemBuild" removes all of it from our server. The weekly report is not sent from sites whose environment type is local or development. The `membuild_community/usage_reports` filter turns all of this off except Help messages an admin sends; the `membuild_community/help` filter turns those off.
* Privacy: https://membuild.com/privacy

The plugin shows no ads and sends nothing else to the plugin's authors.

== Developers ==

Each part of the plugin is a class in `includes/` that registers its own hooks; `includes/class-plugin.php` wires them up. Data lives in custom tables (`{prefix}mbcom_*`) described in `includes/class-install.php`.

**Actions** (all prefixed `membuild_community/`): `post_created`, `post_deleted`, `comment_created`, `comment_edited` (a member changed the words of their own comment), `comment_deleted`, `reaction_changed`, `reported`, `member_restricted`, `level_up`, `message_sent`, `lesson_completed`, `lesson_uncompleted`, `course_completed`, `story_created`, `story_reacted`, `place_created`, `notification_created`, `access_group_added`, `access_group_removed`, `member_blocked`, `quiz_finished` (a member answered a quiz's last question: lesson id, member id, score, number of questions, passed), `certificate_given` (course id, member id), `certificate_removed` (course id, member id, who removed it), `login_after` (under the login form, for other ways to sign in), `app_footer` (the end of the community page, which has no theme or wp_footer). Points and notifications are themselves built on these actions.

**Filters**: `membuild_community/points_rules` (points per action and daily caps), `membuild_community/level_thresholds` (points needed per level), `membuild_community/in_access_group` (decide access-group membership your own way, e.g. from a membership plugin), `membuild_community/send_protected_file` (let your server send protected files, e.g. with X-Accel-Redirect), `membuild_community/daily_upload_bytes` (how much a member may upload per day; 2 GB by default, no limit for admins and moderators), `membuild_community/github_updates` (return false to stop checking GitHub for updates), `membuild_community/usage_reports` (return false to send no reports to MemBuild), `membuild_community/help` (return false so the Help tab never contacts MemBuild), `membuild_community/map_tiles` and `membuild_community/geocode_url` (Places' map tiles and address lookup), `membuild_community/certificate` (what a certificate says, in the app and its PDF).

**WP-CLI**: `wp mbcom recount-points` (recount totals and levels from the points ledger), `wp mbcom rebuild-points` (replay all activity into points), and `wp mbcom seed` for demo content.

**Encryption key**: private messages and stored passwords are encrypted with a key created in `wp-content/mbcom-key.php`. To keep it in wp-config.php instead, add `define( 'MEMBUILD_COMMUNITY_KEY', '…64 hexadecimal characters…' );` with the same value. Back it up: without it, encrypted messages can't be read. Admins are asked to save a copy (Community settings → Advanced → Encryption key, which also shows and downloads it). Some backup and migration plugins only copy the uploads, plugins and themes folders, not loose files in wp-content, so check yours includes `mbcom-key.php`. If a moved or restored site lost the key, messages pause instead of being locked with a new key, and the saved copy can be pasted back in the same place.

**Protected files on nginx and OpenLiteSpeed**: lesson files and photos in private messages live in `wp-content/uploads/mbcom-private/`, which Apache and IIS block automatically. On nginx, add `location ^~ /wp-content/uploads/mbcom-private/ { deny all; }` to your site's configuration. On OpenLiteSpeed, add `RewriteRule ^wp-content/uploads/mbcom-private/ - [F,L]` near the top of the `.htaccess` file in your site's main folder. Site Health tells you if the folder is reachable from the web.

== Copyright ==

Copyright (C) 2026 Danica Louwe (MemBuild, https://membuild.com). Released under the GNU General Public License, version 2 or later: you may use, change and share it. Copies must keep the copyright notices, and changed copies must say what was changed. "MemBuild" is the author's name and brand, and isn't licensed for other products.

== Credits ==

The community app is built with these open-source libraries, bundled in `assets/build/` (their licences are compatible with the GPL):

* Vue and Vue Router (MIT)
* hls.js, for streaming video (Apache-2.0)
* Mediabunny, for compressing videos in the browser (MPL-2.0)
* Leaflet and Leaflet.markercluster, for the Places map (BSD-2-Clause, MIT)
* Emoji names and categories from emojibase-data (MIT)
* jsPDF, for saving receipts and certificates as PDF files (MIT; loaded only when someone saves one)
* qrcode-generator, for the QR code on certificates, made in the browser so the link never goes to an outside service (MIT)

== Source code ==

The community app is written in Vue and compiled into `assets/build/`. Its full, readable source is included in the `source/` folder, with the build setup (`package.json`, `vite.config.js`). To rebuild it: `cd source && npm install && npx vite build --outDir ../assets/build --emptyOutDir`.

== Screenshots ==

1. The feed, with stories, reels and the post form.
2. Reels.
3. Docked chat windows and the notifications menu.
4. A member profile.
5. Community settings.

== Changelog ==

= 1.24.11 =
* Changed: communities start in Light. Owners can still pick Auto (match each device) or Dark in Settings › Your community, and members can still pick their own look in their menu. A community left on Auto, the old default, moves to Light; if you picked Auto on purpose, pick it again.
* Improved: the page opens in its look straight away, with no flash of dark on a dark-mode phone or computer, and the phone's top bar and the installed app's opening screen match it.

= 1.24.10 =
* New: Reply opens a box right under the comment, on Home and in an opened post, with the person's name already in it. Your words stay in the box until they are sent, and leaving a half-written reply asks first.
* Improved: pop-ups sit beside the round buttons instead of over them, and fit their words. The Settings save bar and the I'm going button on phones leave room for them too.
* Fixed: on phones, the team's round eye button no longer covers the words you are typing.
* Fixed: on a lesson, small tablets and phones held sideways show the chat buttons and an open chat above the lesson bar, not behind it.
* Improved: on a phone held sideways, Course contents and the tabs scroll away, so the lesson gets the space.
* Improved: an event's "Your time" names the day when it is a different day for you. The event's city shows only when the address is clear about it, and past events keep the date of the place.
* Improved: a new page is read out by screen readers, which also say which reaction is yours. The menus on a chat message and a reel close with Escape and follow the arrow keys.
* Fixed: when a save fails, a moved lesson or section, an email choice and a story reaction go back to what is saved, and the page says so.
* Fixed: a new time for an event that was already cancelled no longer tells everyone going.
* Fixed: the Leaderboard and Levels & points say when they didn't load, with Try again.
* Fixed: a lesson that opens while the course is on screen opens on the next tap, without a reload, and Next lights up by itself.
* Fixed: chat windows no longer run off a narrow screen beside New message, and a chat window that folds keeps the words you typed. The chat menu offers Block only where blocking works.
* Fixed: in Moderation, Take it down and mute says so when only the mute failed.
* Fixed: very long words in a text story fit its small tile.
* For developers: the membuild_community/comment_created action has a fourth value, the member whose comment was answered (0 for a comment on the post).

= 1.24.9 =
* New: event emails (reminders and the rest) also show the event in each member's own time, when it differs from the event's. The app notes each member's time zone when they open it.
* Fixed: when something can't load (no connection, a server error), the page now says why. Before, some showed an empty list, false words like "No members yet." or "Seen by 0", or stayed on Loading for good. This covers Alerts, Members, Messages, Reels, stories, Places, events, profiles, Saved posts, Search, comments, lessons, the Classroom, Moderation and Settings. Home, Saved posts, Reels, Search and profiles have Try again.
* Fixed: a post that couldn't be sent is no longer lost while you write another one, or after Share on Home from a course or certificate. It comes back with its own topic and video choice.
* Fixed: a private reply to a story stays with the story it was written to, instead of moving to the next person's.
* Fixed: a video story after a paused one plays, and the stories no longer stay paused after their menu or a reply.
* Fixed: a post opened from an alert or a link shows your Like and the comment count as they change.
* Fixed: in New message, typing a name and pressing Enter straight away picks that person, not the first one in the list.
* Fixed: after a quiz, Next lesson opens the next lesson, not its quiz. A lesson that failed to load can be opened again without a reload.
* Fixed: lists no longer show the answer for a tab you already left, in Alerts and Moderation, and a double press on Mute or Ban sends it once.
* Fixed: in Settings › Memberships, a step that fails says so in the window you are in.
* Fixed: in New event with Repeats on, clearing the date or start time no longer makes the whole form disappear. Switching between Online, In person and Both with an empty date no longer puts a false entry on the Problems page.
* Fixed: on the Leaderboard, if a tab can't load, the tab of the list still on screen stays lit.
* Fixed: very long words with no spaces wrap instead of running off the screen, in level names, certificates, topics, memberships, the login pages and the course builder.
* Fixed: on phones, "Download the row" on Import's check page and the "Wait 7 days" pills on the Course map are easier to tap, and the tag above an event's title is as wide as its words again.
* Fixed: menus for adding a role or a membership close with Escape or a click elsewhere. Screen readers now say which person, feeling or reaction you picked, and the keyboard keeps its place in three more windows.

= 1.24.8 =
* Fixed: in New message on phones, a tap anywhere on a picked person's name takes them off, not only the small x.
* Fixed: a very long word with no spaces in a member's name, About you line or place wraps on their profile and in the owner's windows, instead of pushing the page sideways.
* Fixed: on phones, the x that cancels a reply in a chat is easier to tap.
* Fixed: a new group chat's name stops at 80 characters, the same as Rename group, so renaming no longer cuts it.
* Fixed: the button that loads older alerts says "See previous alerts".

= 1.24.7 =
* New: Create story and New reel can record a video with the camera, right in the app. Videos stay sharp (full HD) instead of the 480 × 360 the phone gives websites. Up to 60 seconds, with Switch camera and Record again. On a computer the webcam video is kept tall, like a phone's.
* New: story videos start with sound when you tap a story, and your sound choice (on or off) is remembered for stories and reels.
* Fixed: a story or reel video no longer stays stuck at 50% while it's being prepared. Video stories now play on iPhones, a video no longer plays behind the photo before it, and a story's picture in the list is no longer black.
* Fixed: on phones, filter pills (Classroom, Members, Home's topics) are one row that scrolls sideways with a fade at the end, instead of pushing the page sideways or being cut off.
* Fixed: a menu with no room below it, like the quiz editor's "What kind of question?", opens upward instead of behind the tab bar. Comment menus at the end of an opened post open upward too.
* Fixed: when Search can't reach the site, it says "Search didn't work" with Try again, instead of "Nothing matches".
* Fixed: a link to a post that was deleted, or is in a course or topic you don't have, now says so at the top of the page instead of just opening Home.
* Fixed: on screens up to 767px wide, New event's Cancel and Publish event stay above the tab bar, and the "See it as a member" button no longer covers them.
* Fixed: Pin to top and Unpin post on a topic's page and on Home move the post straight away, and an unpinned post no longer disappears until a reload.
* Fixed: comments: your own new comment or reply no longer shows twice, replying with replies closed shows the earlier ones, Edit comment's Cancel and Save stay in sight, and Enter while typing Japanese or Chinese no longer sends.
* Fixed: a very long word with no spaces in a course, section, lesson or topic name wraps instead of running off the page.
* Fixed: the Create story cards and the gold reaction words are easier to read, more small buttons are easier to tap on phones, and the keyboard keeps its place in quizzes and the photo viewer.

= 1.24.6 =
* Fixed: on sites behind Cloudflare, when something outside the site doesn't answer (the map search, sending an email, a Bunny video upload, adding the two-step log-in plugin from WordPress.org, or MemBuild itself), you now see what went wrong instead of "Something went wrong (error 502)".

= 1.24.5 =
* Fixed: on phones, the small links and buttons under a post (See more, the reactions count, comments, View more comments) and in the comment box are easier to tap.
* Fixed: on phones, the chat buttons, the story reaction faces, a place's website and phone links, Leaderboard names and the x on a course in Settings › Memberships are easier to tap.
* Fixed: in a chat, a photo that fails to upload shows a red outline right away, with "A photo failed to upload." under it, so it's clear before you press Send.
* Fixed: when the app can't copy a link by itself, it opens its own "Copy this link" box with the link selected, instead of the browser's box. Settings › Video's webhook link uses the same box, also on sites without https.
* Fixed: on phones, "We couldn't open this photo" when making a story or reel is no longer hidden behind the buttons.

= 1.24.4 =
* Fixed: a YouTube or Vimeo stream now becomes the event's replay once it's over, as the event form says. To have no replay, empty the Replay link and it stays empty. Note: on YouTube and Vimeo events where the replay was removed before this update, the stream shows as the replay again; empty the link once more to remove it.
* Fixed: Duplicate keeps the event's cover photo, and deleting one of the two events leaves the other its photo.
* Fixed: an event that repeats monthly on the 29th, 30th or 31st now lands on the last day of shorter months instead of drifting.
* Fixed: reels longer than 60 seconds are refused when picked, with a message saying how long the video is.
* Fixed: error messages show in the app's own note instead of the browser's grey alert box.
* Fixed: the story Preview breaks long text the same way as the posted story.
* Fixed: closing New message puts the keyboard back where it was, and on Import the "Download our sample" link no longer sits inside a button.
* Fixed: on phones, more small links are easier to tap (Course map, quiz editor, Settings, reel comments' Close and the wp-admin pages). The look doesn't change.

= 1.24.3 =
* Fixed: unsubscribe links in community emails now work while Coming soon is on.
* Fixed: people with a very long email address can join, and first names at Join stop at 50 characters, like Edit profile.
* Fixed: Coming soon says "Opening soon" once its opening date has passed.
* Fixed: event times outside North America show as GMT+8 or GMT+5:30 instead of a short name like "PST" that could be read as Pacific time. Older time zone names like Asia/Calcutta now work too.
* Fixed: each page has its own browser tab title, like "Classroom · Community name".
* Fixed: a broken photo or video shows "We couldn't open this photo. Try another one." instead of the browser's own words.
* Fixed: in a chat, a photo that can't upload no longer stops Send. It's taken out, the message says why, and the rest is sent.
* Fixed: approving a What's new the member already took back now says so.
* Fixed: a deleted lesson says "This lesson isn't available." instead of "Locked lesson".
* Fixed: with no shop plugin, Billing shows "Nothing to pay for".
* Fixed: on phones, a quick second tap after a full-screen window closes no longer opens another tab.
* Fixed: wording: "No alerts yet.", and the map search message no longer mentions a pin where there is none.
* Fixed: red text is easier to read in dark mode, two small links are easier to tap on phones, and two more long words wrap.

= 1.24.2 =
* Fixed: a double tap on Mark Complete marked a lesson done and then not done. A Mark Complete that can't be saved now says so.
* Fixed: the browser's Back dropped an unsaved quiz question without asking. Two small quiz editor menus now close with Escape or a click outside, and long words no longer run off the quiz page on phones.
* Fixed: a comment that can't be sent no longer stays on "Posting…". A deleted comment leaves Home at once, Delete comment works on the comment shown under a post on Home, and one new comment no longer shows as "2 comments".
* Fixed: a private reply to a story that can't be sent no longer says "Sent" and the words go back in the box. A second reply typed right after the first keeps its spaces.
* Fixed: on sites without https, Share under a post now works.
* Fixed: on Places, nine buttons that did nothing when the request failed now say why. With no connection, I go here says so too. Who's going no longer says "Nobody yet." when the list can't load.
* Fixed: keyboard use on Reels and stories: Space presses the button the keyboard is on, and the arrow keys no longer change the reel behind Report reel or a comment's menu.
* Fixed: the Sort posts and Add to calendar menus close with Escape, and Escape with the topic list open no longer closes the whole post window.
* Fixed: long words with no spaces no longer push the Log in page, Settings › Topics, Settings › Memberships, the search page, group chat names or photo story captions off the screen on phones.
* Fixed: a failed "Mark all as read" now says so.
* Fixed: Open in Maps, Remove… and Withdraw suggestion are easier to tap on phones.
* Fixed: screen readers: the Reactions window's Close button, the Finish setting up progress bar and the Address box on place and event forms.
* Fixed: in wp-admin, the greyed-out Previous or Next under a list has its word in the middle and no longer darkens under the mouse.

= 1.24.1 =
* Fixed: Help said "This site is set not to contact MemBuild" on sites that turned off the weekly usage report. Sending a message is something you ask for, so it now works there too. The `membuild_community/help` filter turns it off.

= 1.24.0 =
* New: the Community pages in the WordPress admin have a new, calmer look, in WordPress's own font and blue: tabs across the top, one title row per page, flat cards, and lists that work on a phone. "Version x · by MemBuild" sits at the top right.
* New: Overview shows what needs you first (reports to review, quiet members, plugin errors), a Courses and events card (lessons finished, quizzes passed, certificates, the next event) and a chart of posts and comments by day.
* New: Members can be filtered by Quiet (not seen in 30 days), Muted and Banned, and show each member's courses. Tick members to mute, ban, lift or add them to a group in one go; a banned member is never turned into a muted one.
* New: Posts and Comments have a Reported filter, with "Keep, close the reports". Posts show polls, reels, events and pins at a glance, and Delete offers "Hide instead".
* New: Courses shows who started and finished each course, certificates given, and for one course each member's progress, last lesson and quiz result, with a Stuck filter (no lesson in 14 days).
* New: Export has spreadsheets for quiz results, certificates and event sign-ups.
* New: Problems lists what was caught with where it happened and a "Send to MemBuild" link.
* New: a Help tab. Send MemBuild a problem, an idea or kind words, with a Loom link and up to 3 screenshots. Each message gets a ticket number; answers show here and come by email, and you can reply or mark it solved. There's also a way to buy Danica a coffee.
* Changed: WordPress's "a new version of WordPress is available" notice and the Screen Options tab are hidden on the Community pages only.

= 1.23.1 =
* Fixed: a typed heart "<3", and things like "<-" or "<50", show as typed in posts, comments, chat, bios and everywhere else members write, instead of as code like "&lt;3". The words after them now show in search, email subjects and the WordPress admin lists too. Code that could run in a page is still taken out.
* Fixed: a name with "&" in it, like "Ben & Jerry's", shows as typed in the community, in emails and on certificates, instead of "Ben &amp; Jerry's". This works for names saved before too.
* Fixed: editing an online event from another time zone no longer moves it. The form shows an online event in your own time, and only sends a new time when you change it, so fixing a title doesn't tell everyone going about a new time. Switching between online and in person keeps the same moment.
* Fixed: a repeating event shows once on Home, as its first date, instead of up to 13 cards at the top. The later dates are in Events, and the "new posts" count counts it once.

= 1.23.0 =
* New: certificates have a QR code for their check link. On the PDF it sits in the bottom right with "Scan to check" under it, in place of the written "Check it at" link. Under your own certificate, the Check link box shows the same code beside the link. Anyone can scan it with a phone camera to open the page that says the certificate is real. It shows only when you let anyone check a certificate, and it's made in the browser, so the link never goes to an outside service.
* Changed: downloaded certificate and receipt PDFs have tidy file names, like "Membership Makers - Certificate - Start Here.pdf". Characters that computers and phones won't take in a file name are changed or left out ("A/B" becomes "A-B", "Course: Basics" becomes "Course - Basics"), and very long titles are cut at a word.

= 1.22.2 =
* Fixed: on phones, the month on an event's little calendar date is easier to read everywhere it shows: search, the Places list and a course's start date now match event cards and the Events list. Every date tile now has the same look on every screen, and past events in search have a grey month.

= 1.22.1 =
* Changed: as soon as a member answers a quiz question, every right answer is marked "Right answer", whether they picked it or not. A right answer they missed has a dashed green outline, and a pick that isn't right says "Not right". The Right or Wrong mark and the Why show for every kind of question, including one right answer and true or false. See your answers shows the right answers too, after a pass or a fail.
* Fixed: on phones, comments under a post on Home and in a course's All posts no longer have a big empty gap below them, and an event's Join button no longer grows taller than it should.
* Fixed: a very long word or web address in an event's title, description, place name or address wraps instead of pushing the page sideways or being cut off. The same goes for place cards, the map's place card and the next event on the login page.
* Fixed: a cancelled event no longer says when its Join button turns on.
* Fixed: on phones, small links and buttons are easier to tap: Add to calendar, See who's going, the event's Cancel and Delete links, how comments are sorted, and the links and Show button on the login, join and forgot password pages.
* Fixed: on phones, the weekday on the login page's next event is easier to read.
* Fixed: with Places turned off, its address goes back to Home, an event's place name is plain text instead of a link, and opening the event form no longer leaves an error in the browser's console. Editing an event that was at one of your Places shows its place name and address, so you can still change where it is.
* Fixed: the level-up card waits until the "You finished the course" box is closed, so the two never cover each other.
* Fixed: a lesson's days box snaps to a whole number from 1 to 365 when you leave it, so what you see is what's saved.

= 1.22.0 =
* New: quizzes. Add one to any lesson from the lesson editor: questions with one right answer, more than one, or true or false, an optional picture and an optional "Why this is the answer". Choose the pass mark and whether members can move on without passing.
* New: members take a quiz one question at a time and see right or wrong with the Why after each answer. Answers are checked on your server, and the right answers show only once they pass. Courses in order wait for the quiz to be passed before the next lesson opens.
* New: How are members doing shows on each quiz once someone has tried it: how many passed and the hardest question. Tries from See as member aren't counted.
* New: certificates. Settings → Certificates gives members one when they finish a course (all courses or chosen ones), with your logo, main color, title and signature. Members download it as a PDF, share it on Home, and get a private link anyone can use to check it's real.
* New: certificates show on profiles. Owners and moderators can remove one; its check link then says "Not found or removed".
* New: guessing certificate check codes is limited to 30 wrong codes an hour from one address. A real code always opens. Sites behind Cloudflare or another proxy can pass the visitor's real address with the membuild_community/visitor_ip filter.
* New: the question editor asks "Leave without saving?" before you lose changes.
* New: course cards say how many quizzes a course has before a member starts, like "3 lessons · 1 quiz".
* New: edit your own comment in place. It shows an "Edited" label.
* New: uploaded reels have a timeline. Tap or drag the bar to skip ahead or back.
* New: Moderation keeps the words that were reported. If a post, comment or profile bio changed after the report, the card shows "Edited after the report" with the words now.
* Changed: importing from LearnDash or Tutor LMS says quizzes aren't brought over and can be added again in the lesson editor.
* Changed: the story ring shows only while someone has a story you haven't seen, and always on your own.
* Changed: on computers, the Home topics row gets round arrows at its ends when there's more to scroll.
* Changed: uploaded reels are made at the intended 2 Mbps, so they load faster.
* Fixed: the course and lesson editor keeps every typed line, bold and lists stay whole, and typing back to the saved words saves them.
* Fixed: bold with italic, or ending in a web address, shows no stray *, and a link typed as HTTPS:// in capitals stays a link.
* Fixed: course settings save to the course they were changed in, one save at a time.
* Fixed: "Not yet" on the course builder's publish question puts the tick back on Draft.
* Fixed: on tablets, a course page ends above its pinned Continue bar.
* Fixed: on phones, reel comments scroll under the comments bar, not over it.

= 1.21.0 =
* New: Settings → Add-ons lists MemBuild's paid add-ons, starting with CRM Connect. Paste the key from your purchase email and install the add-on in one click; every download is checked before it goes on your site.
* New: add-on updates show on WordPress's own update screens while your paid year lasts. When the year ends, the add-on keeps working and only updates stop.
* New: an add-on can add its own page to Settings (CRM Connect adds Settings → CRM, under Members and access).
* On a multisite network, add-ons are managed from the main site.
* Fixed: the phone app reloads itself after an update instead of showing a white screen, and never over a post you're writing.
* Fixed: Settings → Security no longer says two-step login is on when the Two Factor plugin is installed but doesn't load, and says when it's installed but switched off.
* Fixed: turning on two-step login says "Turning on…" instead of "Installing…" when Two Factor is already there.

= 1.20.0 =
* New: Two-step login. Settings → Security turns it on with one switch (it adds the free Two Factor plugin from WordPress.org, or uses the copy already there). Choose who has to use it: anyone who wants it, you and your team, or everyone.
* New: after the password, and after an emailed login link, the community login page asks for the code in the community's own look. Members set it up from Edit profile → Two-step login (an app with a QR code, email codes, or recovery codes) and never see the WordPress dashboard.
* New: Settings has a page for each section, in a grouped menu, with Search settings. Each page has its own save bar, and Settings opens on the page you used last. Old Settings links still land on the right page.
* New: the Settings menu shows how many reports are waiting in Moderation.
* Fixed: pressing Escape to close a dropdown inside a pop-up (such as "Poll closes" in Create post) no longer asks "Discard this post?".

= 1.19.0 =
* New: Import brings courses from LearnDash and Tutor LMS (free and Pro), even with them switched off. Sections, lessons, text, videos, files and cover pictures come into the Classroom, with students, what they finished and when, who finished the whole course, and lesson timing.
* New: paid courses, LearnDash groups and Tutor Pro plans become memberships with the same people in them. Their old price shows on the Get access button until you choose how people buy.
* New: points can be worked out from finished lessons, so long-time students start at the right level.
* New: importing again brings only new courses, and Check says when there's nothing new. Undo takes back what an import brought; students stay members.
* Fixed: a lesson video from an earlier community import no longer goes missing a day later.
* Fixed: a confirm box no longer jumps the page back to the top.
* Fixed: the Settings side menu marks the section you're looking at.

= 1.18.8 =
* Fixed (security): comment feeds no longer name a private upload or print its file address through a reply to an old comment on that upload. Those replies are left out of feeds.
* Fixed: a community address in another alphabet, such as /社区, now opens when someone types it.
* Fixed: the Media Library's list view no longer shows private community uploads, the same as its grid.

= 1.18.7 =
* Fixed: on a site installed in a subfolder, visitors who joined from "See all events", "Open the Classroom" or "See the courses" no longer land on a page that doesn't exist.
* Fixed: on a site installed in a subfolder, logging in from a saved community link now returns to that page.
* Fixed: when sign-ups are closed, a website button that goes to Log in still takes the person on to the events or courses afterward.

= 1.18.6 =
* Fixed (security): logged-out visitors can no longer find a private upload's address, name or title through WordPress's attachment links, feeds, search, embed previews, media API or comments. If your server doesn't block the protected files folder, which is common on nginx and OpenLiteSpeed, please add the rule that Site Health shows you.
* Fixed: changing the community's address keeps old links working, including links in emails already sent, login links and links saved in chats. They go to the same place at the new address. A page you make at an old address comes first. This covers address changes made from this version on.
* Fixed: after a change of address, the old one no longer half-opens the community or overrides a page made there.
* Fixed: website buttons saved before a change of address still show the right words for visitors and members.
* Changed: Settings says old links keep working, and that members who added the app to their phone may need to add it again.
* Changed: Site Health and the readme give the rule for OpenLiteSpeed as well as nginx.

= 1.18.5 =
* Fixed: errors from a visitor's browser extensions are no longer reported as problems with the plugin.

= 1.18.4 =
* Fixed: words and photos that came back to the message box after a failed send are still there if you leave the chat and return.
* Fixed: if a host refuses the database change from 1.18.3, messages still send and a resend isn't saved twice. The site owner sees it under Problems, the plugin tries again every hour, and the entry goes away once it works.
* Fixed: on iPhones before iOS 16, a stalled connection now ends with a plain message instead of waiting forever.
* Changed: a message stops waiting at the first photo that fails, and the words and other photos go back in the box.
* Fixed: a photo added to words that came back in the box is no longer dropped when you send.
* Fixed: when a photo-only message fails after you leave its chat, the message no longer says your words are back.
* Fixed: a resend at the same moment as the first send no longer says a photo is unavailable.
* Fixed: the Problems list keeps track of the right entry when it's full, and Delete everything also removes the list.

= 1.18.3 =
* Fixed: a message sent twice because the answer got lost, even with photos or at the same moment, is saved only once.
* Fixed: a message with photos still uploading goes to the chat it was written in, even if you switch chats meanwhile.
* Changed: if a message fails after you leave its chat, your words and photos are back in the box for that chat.
* Changed: a photo that can no longer be used stops the message and only that photo is marked, so words never go out without it.
* Fixed: a stalled connection ends with a plain message instead of waiting forever. Photos take turns on a slow connection so they don't run each other out of time.
* Fixed: a quick second tap on the like button in a chat no longer sends two likes.
* Fixed: after reporting a post that gets hidden for review, the thank-you stays on screen until you close it.

= 1.18.2 =
* Changed: a message that can't be sent says Not sent right away, with Try again, instead of staying on Sending. If a photo failed, the words and the other photos go back in the message box. Trying again won't send a message twice in normal use.
* Changed: in a chat with someone you blocked, the old messages stay readable and a note replaces the message box.
* Changed: the message box stops at 4,000 characters with a small note, so a long message is no longer cut off when it's sent.
* Changed: reporting a reel says Report reel, and a reel hidden for review leaves the Home tray.
* Fixed: on phones, a double tap on Send no longer also sends a like.
* Fixed: on phones, the Block and Report menu on a profile stays on screen.
* Fixed: Share on a reel names the reel it was tapped on, and says Link copied where only copying is possible.
* Fixed: the profile streak says Best: 1 day, not 1 days.
* Fixed: on phones, Add on your profile, Hide on the welcome list and Mark all as read are easier to tap.
* Fixed: a long link with no spaces wraps in the message box instead of pushing the chat off the screen.

= 1.18.1 =
* Changed: the post menu says Unsave instead of Remove from saved, and grows to fit its longest item, so its choices stay on one line.

= 1.18.0 =
* New: polls. A post can ask a question with up to 6 choices. One tap votes, and nobody can see who voted how. The owner can switch Polls off in Settings › Features.
* New: saved posts. Members save a post from its ⋯ menu and find it again on their private Saved page.
* Changed: the plugin's menu icon and the tile on its dashboard pages always show the MemBuild logo, even when the community has its own.

= 1.17.3 =
* Fixed: the login and community pages (and the home page, on sites with a Site Icon) no longer stop with a critical error after adding a logo, an app icon or a Site Icon.

= 1.17.2 =
* Fixed: opening a website page in the block editor no longer shows a PHP warning above the editor for a moment.
* Changed: the logo hint in Settings › Main website says which logos get a frame (logos on white).

= 1.17.1 =
* Fixed: on sites that made their website pages before 1.17, the Compare table on Pricing was empty. It shows its rows again.
* Fixed: a logo on its own coloured tile, like an app icon, no longer gets a white frame in the website header. Logos on white still get a small frame.
* Changed: the plugin's update notes in WordPress show as a list, with New, Changed and Fixed in bold.

= 1.17.0 =
* New: four more website pages: Events (with a live upcoming-events block), Welcome, Blog with a single-post layout, and Page not found.
* New: Coming soon. Before you open, visitors see one page with an email box while you and your team see the whole site. Pick an opening day, download the list as a CSV, and everyone on it gets one "We're open" email on the day. Every email has a one-click unsubscribe.
* New: the website pages use your words, main colour, logo and name. Phones get a menu with Log in next to it; signed-in members see their face, and Join buttons say "Go to the community".
* Changed: website links are worked out when someone looks, so moving from staging to live doesn't break them. Visitors who tap a course or event go to Join, then land on what they tapped.
* Changed: sample reviews are marked placeholders, live numbers only show once the community is busy, and the money-back promise shows on Pricing, the FAQ and checkout. New Support email setting for Contact & help.
* New: the Plans block has a "Show a free plan" switch and editable wording; sections have names and light locks in the block editor.
* New: Settings › Video can protect Bunny video links, with a plain Turn off. A video that's too big or fails says so in plain words. New: a "No Bunny account yet?" sign-up link.
* Changed: "Add to your phone" in the menu shows your app icon, and only on phones and tablets.
* Changed: the course editor keeps its name, Published or Draft, Saved and tabs pinned at the top while you scroll. "See the course" opens in a new tab; the Done buttons are gone. On phones the tabs read Map, Lessons, Settings.
* Changed: every on/off switch shares one style.

= 1.16.3 =
* Changed: one look for anything picked. Pills, tabs, switches and choice cards use a light tint of your main colour; ticks are main-colour boxes; colour circles all get the same ring.
* Changed: buttons come in three heights: 52 for main, create and dialog buttons, 44 for buttons inside a card or row, 40 for filters.
* Changed: deleting a membership, lesson or course is a quiet last row with a "Delete..." button. Red only shows in the box that asks you to confirm.
* Changed: on phones, a Settings section keeps a back bar with its name at the top while you scroll. Memberships shows its title once, and the price choice and Main color circles fit on one line.
* New: the Joining preview has a Log in | Join switch. Clicking into "Join page headline" shows the Join page, and your words appear as you type.
* New: a Places search that finds nothing says so, with Clear search, and the list follows the search. Pending is a filter like Members and Places. The zoom buttons no longer sit under the search on narrow windows.
* Changed: calmer page switching. Pages you've just visited come back instantly where you left them and refresh quietly; only the middle of the screen fades; cards rise in only the first time; loading shapes wait a moment and match the page.
* Fixed: a dialog left open no longer stays on screen after going Back; small colour, spacing and label fixes.

= 1.16.2 =
* Changed: Import with more than one community plugin on the site shows one main button, on the one with the most members ("The biggest, so start here."). The others are listed under "Also on this site".
* Changed: an online event says when Join turns on, and "No replay for this one", once, beside Online, instead of twice.
* New: a new post shows "Posted" with a ring in the main colour for a few seconds and is scrolled into view. Posted under a topic that isn't showing, a note says where, with View post.
* Changed: a failed test email says what went wrong in plain words (your host's mail, Resend's key or sending address, your email server's login or address). The original error is under "Details for your host", with Copy.
* Fixed: wording. "the button for VIP Members" (was "VIP Members's"), "This removes the lesson" for a course with one lesson, the lesson question box is titled "Ask a question" with an Ask button, the bell is called Alerts everywhere, "humor".

= 1.16.1 =
* Fixed: "Already paid? Check again" always answers. If no payment is found yet, the box says so and what to check. If it is found, the box closes and the course opens.
* Fixed: the first in-person event at a place starts from that place's time zone (from its map pin), not the host's, and asks the host to check it once.
* Fixed: Add to calendar points to the event's page, never the join link, so the link isn't handed out before the Join button turns on.
* Fixed: staff and the person who shared it can remove a place's What's new, even after it's approved.
* Fixed: on phones the Places map drops the +/- buttons (pinch to zoom) and the map credit is no longer hidden.
* Fixed: taking back a reaction takes your name off the author's alert; if you were the only one, the alert goes.
* Fixed: text stories on light colours (Sun, Peach, Candy, Lime) use dark words so they're easy to read.
* Fixed: on phones every small button has a 44px tap area without changing its look: header buttons, post and comment actions, chat buttons, the Reels buttons and map pins. The admin view switch no longer covers the Reels menu.
* Fixed: on phones small text is at least 13px: event dates, chat times, "Seen", Reels counts and level badges.
* Fixed: pop-up headers no longer count as a second page banner for screen readers, loading spinners are announced, and with reduced motion on, reels and reel cards wait for a tap instead of playing on their own.

= 1.16.0 =
* New: courses can open on a start date. In Course settings, "How does this course open?" has three answers: All at once, From when they join, or On a start date. With a start date everyone moves together: each lesson opens a set number of days after that day, for everyone. Members who join late find the lessons so far already open.
* New: "What's the difference?" next to that question explains each answer in plain words, with an example. It opens under the link on a computer and from the bottom on a phone.
* New: before a course starts, members see "Starts Mon, Nov 16" on the Classroom card and the main button, and the overview says Lesson 1 opens then and that they'll get an alert. Each lesson shows its own opening date.
* Changed: moving a start date earlier, or switching to All at once, tells waiting members right away. The alerts go out in the background, and nobody gets the same lesson alert twice.
* Changed: lesson opening days follow the site's time zone everywhere (lesson list, Course map, search, the "next lesson opens" note), so members in other time zones see the same day.
* Changed: a member who has caught up with every open lesson lands on the course overview, which shows when the next lesson opens, not back on lesson 1.
* Changed: "No, one at a time" now reads "Finish one to open the next."
* Fixed: in a course set to go in order, the builder's Lessons tab says "After lesson N", like the Course map. The course overview counts opening a lesson as starting, so it shows the real opening dates and Continue.
* Fixed: locked lessons no longer log errors in the browser console. Deleting a member removes their alerts and their name from shared ones, and their course records.
* Fixed: date boxes ignore half-typed dates and dates that don't exist.

= 1.15.3 =
* Changed: when nobody is on the Places map yet, the panel shows one short invite ("Let members near you find you", with Show me on the map) instead of an empty "Members · 0" heading. On phones it is a single short line.

= 1.15.2 =
* Fixed: editing a post and changing its topic showed an error and left the window open. The "Add a topic" list no longer runs off the screen on phones.
* Fixed: on phones, the Discard and Share bar in Create reel and Create story sat over the middle of the picture. On Reels, Search no longer hides under New reel.
* Fixed: the links in the phone Menu and the "Your account" menu can be reached with the keyboard, and Tab stays inside the open phone menu. The story viewer keeps keyboard focus inside it. Settings on a computer no longer opens far down the page at Joining.
* Fixed: in a course that opens lessons over time, finished lessons could show as locked again. The Course map shows the right opening dates for in-order courses. Finishing a course a second time no longer shows points that weren't given.
* Fixed: deleting a course or lesson now removes its files, video and cover. Deleting an event removes its "scheduled an event" alerts, which led to a missing page.
* Fixed: a chat with someone whose account was deleted says "Former member" and takes no new messages.
* Fixed: the Terms page and sign-up link settings only save a real web address.
* Fixed: "replied to your comment" alerts open the post at that comment.
* Fixed: the next-event note on the login page shows its time zone ("6:00 PM EDT").
* Fixed: dark mode. Selected rows are a softer tint and their text is easier to read; the red Cancel and Delete event links are clearer.
* Changed: clearer focus rings, names for the phone course buttons for screen readers, no grey smudge in the top corner, one empty message in Messages when there are no chats, and the "view as member" button no longer covers controls on phones.
* Changed: smaller fixes to topic pills on phones, the web address box in Settings, lesson timing choices and the Members "Joined" column in wp-admin. Import says "1 course". The old "Updates & usage" name now reads "News from MemBuild" everywhere.

= 1.15.1 =
* Fixed: "Active this week" in wp-admin could show more people than there are members. Deleted accounts left their points and level behind; now they go with the account, and this update clears the ones left from before (this also corrects the leaderboard and each level's share of members).
* Changed: For you beside the Home feed shows the event's name on its own line and the day under it ("Thursday · 6:00 PM"), so an event called "Thursday Q&A" no longer reads "Thursday Q&A Thursday".
* Changed: new screenshots in the README, from the 1.15 demo, in light and dark.

= 1.15.0 =
* New: Log in and Join are led by you, the host: your photo with one line about what members get, your name as "Host of …", the next live call when there's one this week, and members' faces on Join once there are a few. Day one works too: no photo shows your logo.
* New: "Email me a login link" on Log in. Members get a link that works once, for 15 minutes, and press Log in to use it (email scanners can't use it up). People who run the site keep their password. Switch it off in Settings › Joining & logging in.
* New: Settings › Joining & logging in: Photo (or your profile photo), Host, Your line, Join page headline, a live preview of the login page, and "Show what's happening".
* New: main website starter pages. Settings › Main website › Create my starter pages makes Home, Pricing, About, Courses, Community guidelines, Contact & help, Privacy, Terms and Refunds from core blocks, with live courses, events, plans and member faces, the matching header and footer. Remove puts them in the bin and puts everything back.
* Changed: Join asks for three things (first name, email, password) and says what members get. Errors are one plain line; an email that already has an account says so under the box, with Log in and reset links.
* Changed: Checkout says "Join VIP." over FluentCart's form, with labels above the boxes and a "Back to the plans" link. Members see "Paying as …" instead of Name and Email; visitors get "Already a member? Log in first".
* Changed: Thank you is just "You're in." in the middle and the way into the community. New buyers are told a password link is on its way; a payment still confirming shows "Almost there."
* Changed: the login, join, checkout and thank-you pages are light, unless the member picked Dark (or Auto) in the community.
* Fixed: making the starter pages no longer leaves the privacy page at /privacy-policy-2/ (WordPress's unpublished draft steps aside, and gets its address back on Remove).

= 1.14.5 =
* Changed: on phones, Home works like Facebook. Search sits beside Messages, "What's on your mind?" joins the top bar with just the photo button, and scrolling down slides the top and bottom bars away (scrolling up brings them back).
* New: pull down at the top of Home on a phone to get the newest posts.
* Changed: tall videos and reels in Home fill the width of a phone, in a 4:5 frame.
* Changed: holding Like and sliding to a reaction is smoother, and the face under your finger rises clear of it.
* Changed: in chat on a phone, Send keeps the keyboard up for the next message, and the return key starts a new line.
* Fixed: opening Settings no longer scrolls down to Import by itself.
* Fixed: on iPhone, a blank strip could show under the bottom bar after the keyboard closed (Reels, Alerts, the menu).

= 1.14.4 =
* Changed: on phones, hold Like and slide to a reaction, then let go to pick it, as on Facebook (posts and comments).
* Fixed: on iPhone, full-screen windows (a post and its comments, Create post) started under the clock, so Close couldn't be tapped. They start below it now.
* Fixed: on phones, an open chat lost its header (back, face and name) when the keyboard opened. The chat is now full screen and the header stays on top, with the newest message in view.
* Fixed: on iPhone, the Reels sound button, and YouTube's own buttons on YouTube reels, sat under the clock. They can be tapped now.
* Fixed: sharing a finished course made Create post wider than a phone screen. It fits again, with a small course card.
* Security: a Bunny Stream upload is checked for its real size once Bunny has it, and one over 2 GB is removed.

= 1.14.3 =
* Changed: Settings use plain, everyday words throughout, with short "why" notes where a choice needs one.
* Changed: "Light or dark, to start with?" in Settings is now one bar (Auto, Light, Dark) that shows the look as you tap it. The same bar, icons only, is in the profile menu, and Settings explains that members can still pick their own there.
* Changed: "When the plugin is removed" is now a calm choice between Keep everything (the safe default) and Delete everything, with a clear check before deleting.
* Changed: confirm boxes can show a yellow note and a tick-to-confirm box.

= 1.14.2 =
* Fixed: in Chrome and other browsers that hide where a form comes from, logging in on the community's login page always said "The page timed out" (since 1.13.7). Those logins work again, and forms sent from other websites are still refused.

= 1.14.1 =
* Fixed: logging in could keep saying "The page timed out" when the browser still held an old login that had already ended. The login, join and password pages now clear that old login first, so the form works the first time.

= 1.14.0 =
* Topics: label posts with a subject (Introductions, Wins, Questions…) and let members filter Home by it. Make them in Settings › Topics. A topic can be for one membership only, or only the team can post in it. Adding a topic to a post is never required.
* Moderators can move a post to another topic, and its author is told.
* Import: bring your community over from BuddyBoss, BuddyPress, PeepSo or FluentCommunity, even with the old plugin switched off. Members' profiles, posts, comments, reactions, chats, groups (as topics), FluentCommunity courses and points come along. Check first (nothing changes), then it runs in the background with Pause. Import again any time: only what's new comes over.
* Import members from a spreadsheet (CSV or Excel), with steps for Kajabi, Mighty Networks, Circle and Skool. Columns are matched for you, and new members can get a welcome email.
* Past imports: every import is listed, and each one can be undone on its own.
* Lesson order: a course can let members open lessons in any order, or one at a time (a lesson opens when the one before it is done).
* Course settings are simpler: four short groups, each a plain question.
* Pop-ups take turns: "Lesson done" and a new level no longer cover each other. They're the same size, and sit at the bottom right on computers.
* Every post now uses the same text size, and comments match posts.
* The month on date tiles is a red strip, like a calendar page.
* Fixes: the post menu was cut off on short posts, and an event's day number was too small.

= 1.13.8 =
* Easier to use with a keyboard: a clear focus ring on whatever you're on, a "Skip to content" link as the first stop on every page, and dialogs keep the keyboard inside until you close them.
* Easier to read: a few colours are a little darker so every word passes the 4.5:1 contrast guideline, in light and dark mode (red dates and Live, faint grey text, Helpful, Best answer, the Like and Love words, and your main colour when it's used for words).
* Better with screen readers: every page has a main heading, menus and sections have names, the search box is announced as a list, and photos next to a name aren't read out twice.
* Names in posts and comments are easier to tap.

= 1.13.7 =
* Security: logging in is harder to abuse. Wrong passwords from many places slow an account down instead of locking its owner out, people sharing one internet address (an office, a proxy) no longer lock each other out, the Join and Forgot password pages no longer reveal which emails have accounts, and a login form sent from another site is refused.
* Security: "Keep me logged in" now ends two years after logging in, and editors keep WordPress's usual 14 days.
* Blocking now covers stories (opening, reacting, replying, "Seen by"), group chats, "who reacted", replies and reports.
* Reports only count for posts the reporter can see, so a few accounts can't hide a post they were never shown.
* Limits on stories (30 a day), reactions and story replies, so one member can't flood others.
* Payments: refunding or ending an old order no longer takes away access a newer purchase pays for, and a forwarded receipt link no longer shows the buyer's name and email.
* Uploads count toward the daily limit from the moment they start, updates only install from this plugin's own GitHub releases, and the community can't be shown inside another site's frame.
* Smaller fixes: comment search follows group-only events, courses hidden until they open aren't named on the Leaderboard, and the suggested privacy text is clearer about messages.

= 1.13.6 =
* Ready for Community themes: add-ons that give the community a whole new look. A theme can restyle every screen and fill 27 named places (the Classroom's course list, a post card, the top bar, Lesson done, the Leaderboard's podium and more). Without a theme nothing changes.
* Safe by design: if a theme's piece ever breaks, the community's own version shows instead and Community → Problems says which theme it was. Owner tools, Block, Report and Moderate always stay the community's own.
* Themes can show a member's streak, level and points, and can restyle the picture side of Join and Log in.

= 1.13.5 =
* Dark mode fixes: the Places "New" tag and news box, the Search topic icons, a few green status words and the Reels "more" menu no longer show as bright light-mode patches.
* The "Course finished" badge and the Course map's pulse now use your main colour; before, they were always lime.
* A tidier scale: odd in-between text sizes and corners now snap to the nearest standard step, and event titles and member names share one large size. Most screens look the same; a few lines are a pixel larger.
* Shadows come in three depths (small, pop-up, lifted), so menus, toasts and dialogs sit on the page the same way everywhere.
* Groundwork for Community themes: every text size, corner, colour and shadow now comes from one shared set of settings, so a theme can restyle the whole community at once.

= 1.13.4 =
* Search boxes that look inside one section (a lesson's discussion, Messages, the chats panel, and the emoji, GIF and feeling pickers) now match the filters beside them: the same height, the same grey and round ends, a search icon in each, and a thin ring in your main colour while you type.

= 1.13.3 =
* One look for the shapes every page repeats: the ‹ Back link, page titles and the line under them, red error messages, status tags (Active, Paused, Live now, Saved…) and the round close buttons now look the same everywhere.
* Empty pages say so the same way: Billing, Classroom, Events, Leaderboard, Messages, the chats panel and Reels show an icon in a soft circle, a short title, one line on what to do and a full-size button. An owner's "Create your first course" stands out with a dashed edge.
* Status tags use one colour for one meaning (green good, grey neutral, red needs attention, yellow waiting), and Moderation's tags now follow dark mode.

= 1.13.2 =
* Filters everywhere share one look: Classroom, Leaderboard, Events, Home's Latest and Popular, Messages, the chats and Alerts panels, Members, Search, Moderation, Places, a lesson's sort and who reacted. They are smaller than the page's main buttons (they're a choice, not an action), light green when picked, and still easy to tap on a phone.
* The For you list on Home shows its date as a small calendar page, with the month on a grey strip.

= 1.13.1 =
* Sell memberships with FluentCart: in Settings, Memberships, pick the FluentCart product that sells a membership. "Continue to checkout" on a locked course goes straight to a simple checkout in your community's look (your logo and what they get on the left, only the fields that are needed on the right), then a "You're in" page that opens the course. Members are added when the order is paid and removed on a refund. A cancelled subscription keeps access until the end of what was paid for; a paused one closes it until it's resumed.
* Billing for members who pay with FluentCart: You, Billing lists each paid membership with its price, status and next payment. Billing, membership shows the details and every payment, with Pause, Resume and Cancel (it tells you the date you keep access until) right in the community; only a new card is typed on FluentCart's secure page.
* Receipts open in a box over the page, with Save as PDF that downloads a real PDF of the receipt with your logo.
* Keep me logged in now keeps members logged in for a year, renewed while they keep using the community, so the phone app doesn't keep asking. Site admins keep WordPress's 14 days; Log out still ends it at once.
* The account menu is plainer: no small grey lines under each item, the level number on your photo, and "Add to your phone" in place of "Install the app".
* Leaderboard: the top three on a podium with gold, silver and bronze, a short burst of confetti when the page opens and a few quiet pieces after, round rank numbers and points in green pills; your own row stays in sight at the bottom (and at the top once you scroll past) with a soft glow until you reach it. The levels card is a ladder showing how far you've climbed, and How to earn points matches it. Tablets get one tidy column.
* The menu at the top fits at every window size: on tablets and small laptops each section shows its icon with its word underneath, and icons only where even that is too tight.
* Members without a photo, or whose photo won't load, show their initials instead of a broken image.

= 1.13.0 =
* First week: a short "Finish setting up" checklist for the owner (with Invite people) and a welcome checklist for new members, beside the Home feed. New members get a welcome email to confirm their address; activity emails wait until they do.
* Emails: a new, cleaner look for every email, and the activity email shows comments with photos, replies under your comment and the next event. Messages are never copied into emails.
* Log in and Join: two-column pages with the picture, bigger fields, Show password, Keep me logged in, and clearer steps for a forgotten password.
* Home: a quiet "For you" list on the right on computers, with the next event, the course you're in the middle of and new members this week.
* Alerts: grouped into Today, This week and Earlier, with "Unread · 3", and several level-ups in a row shown as one.
* Messages: All, Unread and Groups tabs that reach every chat, more chats as you scroll, Mute this chat (no emails, not in the count), rename a group right in the chat header, and no bottom bar while a chat is open on a phone.
* Reels: a full-screen Create a reel with a live preview, share a YouTube Short from its link, a ⋯ menu with Report and Remove reel, sound and search buttons on the video, and a calm "Getting your video ready" card while a video is prepared.
* Stories: bigger buttons, Seen by with faces, a full-screen Create a story with more backgrounds, including your community's colour.
* Search: Recent searches, Look around, results grouped by kind with counts, events as their own kind, and a full screen on phones.
* Moderation: a clearer page with Needs you, Done and Muted & banned, each report saying who, why and what members said, and Take it down or Leave it up.
* Settings: choose how many levels (3 to 9) and their points, Minimum age as simple choices, a separate Danger box, memberships that open and close, and a simpler Safety key backup with a clear file name.
* See it as a member is now a small round eye: white in your view, dark with the level while you see it as a member.
* Fixes: "&" in email subjects, long emails in the confirm banner, comment reports settled with their post, and many smaller fixes.

= 1.12.0 =
* Events: a new event page with the time where it's held and in your own time, Add to calendar, and a full-page New event form. Events can be online, in person or both, held at one of your Places, and repeat every week, every 2 weeks or every month.
* Places: one big map with the list in a box at the bottom. Members can show themselves on the map by city, faces in the same city group together, and a place's card opens right by its pin. Search finds cities, members and places, and works with the arrow keys.
* Places: share "What's new" at a place (checked by an admin first), see "Coming up here" for events held there, set opening hours day by day, a phone number with its country code, and who can see a place (everyone or a membership). The map opens on the busiest part of your community.
* See it as a member: admins can switch to a member's view, with any membership and level, from the button at the bottom right.
* Leaderboard: This week, This month and All time, where you stand and how many points to pass the next person, your own row when you're further down, more members as you scroll, and Levels & points with the real point rules.
* Pages show a soft grey outline of what's coming while they load, instead of "Loading…", and move in gently.
* Courses: the owner bar is gone; Course settings and All lessons sit beside "Classroom".
* Fixes: grey buttons have dark text everywhere, removing a place keeps its events, ties on the Leaderboard share a place, and many smaller fixes on phones.

= 1.11.1 =
* Reels: the video gets the whole width (no sidebar), Like, Comments and Share sit beside the video, round up and down arrows move between reels, and one "+ New reel" button sits at the top right.
* Reels: on a computer, comments open in a panel on the right while the reel keeps playing.
* New message opens as a small chat window at the bottom right, like Facebook, instead of a big box in the middle.
* GIFs in a chat open in a small box above the message bar, and the GIF button is a simple filled square.
* Moderation: every tab shows how many are in it, and muting or banning someone from a report about their profile closes the report as "Muted by" or "Banned by".

= 1.11.0 =
* A new Members page: cards with each member's cover photo, where they live and when they joined, a green dot on who's online, and more members as you scroll.
* Online status: a green dot shows who's using the community right now. Members can hide it in Privacy (then they don't see others' dots either), and owners can turn it off.
* A new profile page, with Edit profile, Emails you get and Privacy each on a page of their own. Change your photo or cover with the camera on your profile. The unsubscribe link in emails opens a clear page.
* Memberships: open courses to the people in a membership, and give or take one away on a member's profile. A locked course says how to get in.
* Lessons: one green Completed button, and after you finish a lesson a short countdown takes you to the next one (Stay here stops it). See it as a member now works on phones too.
* Lesson files: a coloured icon for each kind of file, a name the owner chooses, downloads named after the course and lesson, and Preview for PDFs and pictures. Only members who can open the course can get them.
* Sharing a finished course shows the course as a card, and you stay on the course with a "Shared to Home" message and View post. Any post that links to a course shows its card.
* Phones: text and buttons are a little smaller so more fits, the member view bar is one line, and the Menu tab opens your menu.
* Chats open on the newest message, the chat menu is tidier, and Messages has the whole width.
* Fixed: Word, Excel and PowerPoint files couldn't be added to lessons.
* Fixed: Delete post and other "Are you sure?" questions did nothing in some browsers. They now use the community's own box.
* Fixed: holding Like on an iPhone selected text instead of opening the reactions.

= 1.10.1 =
* Fixed: in the course builder, Publish course, Delete lesson and Delete section couldn't be pressed in their "Are you sure?" boxes. They work again.

= 1.10.0 =
* A new Classroom: bigger course cards with members, posts, progress and what to do next, 52px filters, "Continue where you left off", and Show more after 12 courses. Owners see Published or Draft and an Edit button on every card, name a new course before it opens, and can see the Classroom as a member.
* A new lesson page: the course is its own space with Overview, Lesson and All posts, previous and next, and one Mark Complete button that turns into Next lesson. Files have their own Download buttons, and you can search the discussion under a lesson.
* A new course Overview: the cover beside what the course is, every lesson with its type, time and files, About this course, and what people are saying.
* A new course builder: Lessons, Course settings and a Course map. It saves by itself and always says so, has a visual text editor (Heading, Bold, Italic, List, Link, Picture), changes the order by dragging or with Move up and Move down, and asks before publishing or deleting in its own boxes.
* The Course map shows the course the way members travel it, with how many are on each lesson right now, who may be stuck, a Message button, and "Show me how it plays out".
* Lessons that wait now count their days from the day a member starts the course, not the day they joined. Members already part-way through keep their dates. A lesson can also open on a date you pick, the same day for everyone.
* Each course can turn questions off, and can have an About this course text.

= 1.9.8 =
* Long messages in a chat now use the width of the chat window, like Messenger. The React and Reply buttons float beside the message when you point at it instead of taking space from it.

= 1.9.7 =
* A GIF posted on its own in Home now keeps its real size and shape (never taller than 360px) instead of stretching across the whole post. Photos are unchanged.

= 1.9.6 =
* GIFs in comments and messages now show at sticker size, no more than 240px on their longest side, the same as a photo in a comment. Tap one to see it full size. GIFs in posts are unchanged.

= 1.9.5 =
* In Home, a lesson question now leads with its course: the course cover is the picture, the member's face sits on its corner, and the line under the course name says who asked, when, and in which lesson. Same card everywhere else.

= 1.9.4 =
* Lesson questions now show in Home for everyone who has started that course, with the lesson named on the card, so the whole class can answer instead of only whoever opens that lesson. Admins see every course's questions. Course posts still stay off profiles, and pins inside a course stay inside the course.

= 1.9.3 =
* On a slow host a message you had just sent could show twice in the chat for a moment, until the send came back. The copy the chat picks up on its own now replaces the pending one straight away.

= 1.9.2 =
* GIFs in posts showed as a blank box until you scrolled or reloaded: GIPHY sends no still image for the picker, so posts saved without a first frame. New GIF posts now save one, older ones load their first frame, and a GIF starts as soon as a sliver of it is on screen.
* Links into the community can open a chat window directly (?chat=ID), used by the demo site to greet new guests.

= 1.9.1 =
* The row checkboxes in the admin tables were clipped by WordPress's em-sized column; they have their own room now.

= 1.9.0 =
* The wp-admin pages redesigned on the MemBuild Product System, the look shared with MemBuild's other plugins: one panel with the product tile, the version ("up to date", or the newer version on offer), nine pill tabs, the page's title and one line, cards, and a one-line footer. Stat tiles, a pill strip, the 30-day chart with its totals as the legend and a hover card per day, the activity list, Export and Problems all on the same components. Members, Posts, Comments, Files and Courses keep WordPress's tables (sorting, bulk actions, Screen Options) in the new look; the Posts table loses the Type column, which the thumbnail already said.
* DM Sans and DM Mono ship inside the plugin (SIL Open Font License), so the admin pages never load a font from Google.
* The "save a copy of your key" reminder now lives on the Community overview only, inside the panel; the "messages are paused" error still shows on every admin screen.
* Settings ↗ and Open community ↗ open the community in a new tab.
* The Problems page's browser stacks keep the file and line; "Copy link" on a comment can no longer throw.

= 1.8.3 =
* Reactions: hover the reaction pill on a post or a comment to see how many of each kind, like Facebook. After you react, the button shows your reaction (a filled thumb for Like, otherwise its face) instead of the plain thumb. One reaction per person, as before.
* Comments follow Facebook groups, not pages: Like · Reply on the row, everything else behind ⋯ (Copy link, Send in a message, Share… on phones, Report, Delete). The thumbs-down is gone; old dislikes were never counted and stay that way.
* A comment's link opens the post with that comment scrolled to and highlighted. In a chat, a link to a post or comment shows as a preview card (who wrote it, the start of it, its picture) that opens it in place; the chat list says "Shared a post" instead of the address.
* Tablets: the section tabs are seven equal cells, icon over word, and never push the right-hand icons off the bar.

= 1.8.2 =
* Search results show the post's picture: a photo, or a video's still with a play badge (reels in their tall shape), with who posted it on the corner. Plain posts keep the author's avatar.

= 1.8.1 =
* On wide screens the Reels page keeps the left column (Home, Classroom, Members and the rest), with the dark stage filling the space beside it; it used to leave an empty strip where the column belonged.

= 1.8.0 =
* New: Problems. Errors in the plugin's own code are caught on your site: PHP crashes in its files, and errors the community app hits in the browser. Community → Problems lists each one once with how often it happened, the file and line, a stack, and a "Copy for support" box; the overview says when something new was caught. Messages are scrubbed before they're stored (emails, links, quoted text, long numbers and server paths are removed) and nothing a member typed is ever kept. Members never see any of it. With "Share usage" on, the weekly report also carries these lines (file, line, scrubbed message, count; never the stack or the site's address), so a version that breaks somewhere is noticed before anyone writes in.

= 1.7.0 =
* New: "Keep me updated". The Community overview asks once (and once more two weeks after "Not now") for an email address to hear about new features; the card also asks what the community is about and whether to share usage, which is ticked by default. While the card is up, the overview's numbers sit blurred behind it; "Not now" clears the way at once, and anything urgent (reports waiting, a broken host) always shows above it.
* The Community overview in wp-admin redesigned: stat cards with icons and "this week" chips, a pill strip, softer panels, all in the admin colour scheme. Settings has a new "Updates & usage" section with the same choice, a Stop button, the usage switch (moved there from Advanced) and a preview of exactly what's sent. See External services for what each choice sends; nothing identifying leaves the site unless an admin presses "Keep me updated".

= 1.6.0 =
* New: Events. Admins and moderators add a live call, a Q&A or a workshop in one dialog: title, date and time, length, a link, details, a cover, and who can see it. Members see times in their own time zone, tap Going or Interested, add it to Google, Apple or Outlook calendar with the join link inside, and get a reminder the day before and an hour before (in the app and by email). The Join button appears 15 minutes before the start. A YouTube, Vimeo or Twitch live stream plays right on the event page, and becomes the replay afterwards; hosts can also paste a recording link. Each event is a post too, so it shows in the feed with its own discussion. Changing the time or cancelling tells everyone going. Duplicate makes next week's copy in two taps. Built for big communities: reminding 2,000 members takes a few queries, and the emails go out in the email job's batches.
* Facebook's desktop layout on wide screens: the sections are icons across the top (their name shows on hover) and the same sections with their words down the left, with your profile at the top and Messages, Settings and Moderation below a line. Laptops keep the word tabs, tablets get an icon with its word underneath, and phones are unchanged.
* The test runner copies the test file into the container instead of passing it on the command line (it had outgrown the limit).

= 1.5.1 =
* Faster Classroom with many members: lesson completions are now indexed by course, so the course list and course pages stay quick (tested with 2,000 members and 128,000 completed lessons: 75 ms down to 5 ms). The Resources tab loads every file size in one query instead of one per lesson.
* Long courses: modules you've finished start folded, and the outline scrolls to the lesson you're on.
* Fix: lesson titles in the Resources tab no longer show underlined.

= 1.5.0 =
* New: a course overview, like Teachable's or Kajabi's. A course you haven't started, have finished, or can't open yet opens on its first page: description, number of lessons, about how long it takes, files, the instructor, who's taking it, the full outline with locks and opening dates, the newest discussion posts, and one button (Start course, Review, or what unlocks it). A course you're part-way through still opens on your next lesson.
* Classroom: each course card says where you stand (Start, Continue with the lesson to take, Completed, or what unlocks it), shows who's taking it and how lively its discussion is, and opens on your next lesson. "Continue where you left off" sits at the top, with All / In progress / Completed filters.
* Lessons say where you are (module, "Lesson 3 of 12", about how many minutes) and list their files with type and size. Done moves you on to the next lesson; when a video ends, the next one starts in five seconds unless you stay. Finishing a course gets a celebration and a one-tap post to the feed.
* New: lesson discussions. Members post under a lesson the same way as on the feed (photos, GIFs, emoji, reactions, replies). A Helpful vote lifts the most useful posts; staff show as Instructor or Moderator. Posts stay inside the course: only members who can open it see them, and they don't appear in the feed or on profiles.
* New: a Discussion tab with every post in the course, each tagged with its lesson, newest first, with its own search of posts and replies. Course posts show in the main search too, for members of the course.
* New: admins and moderators pin posts to a lesson or to a course (three of each). The person who asked, or staff, can mark a reply as the Best answer; it leads the replies and shows under the post.
* New: a Resources tab with every file in the course. Files in lessons that haven't opened yet show with a lock.
* Fix: locked lessons in the course outline no longer show as very tall rows.

= 1.4.2 =
* The emoji button in posts, comments and chats opens the same panel as chat reactions, like Facebook's: above the button with a pointer to it, "Recently used" at the top, search, every emoji by category, and the category in view highlighted. It stays open for several picks. On phones it's a bottom sheet.
* Fix: the emoji list in "Create post" no longer opens inside the window, cut off and covering the text.

= 1.4.1 =
* Chat reactions work like Messenger: a smiley button, the quick six (❤️ 😆 😮 😢 😡 👍) above the message, and a "+" to react with any emoji. Unsend moved into the ⋮ menu. Reactions sit on the bubble's corner.
* The emoji panel floats above the page (no more scrollbars inside the chat window), with a search box, "Your reactions", every emoji by category, and category tabs. Emoji names come from emojibase (MIT) and load only when the panel opens.

= 1.4.0 =
* New: GIFs from GIPHY. Paste a free GIPHY API key in Community settings → GIFs and a GIF button appears in posts, comments and chats: trending GIFs, search as you type, tap to add. Searches go from members' browsers to GIPHY, and nothing is copied to your site.
* New: GIFs play like on Facebook, as GIPHY's silent looping video version (often a tenth of the GIF's size), only while on screen. With "reduce motion" on, they wait for a tap.
* Fix: rate limits (posts, comments, chats, GIFs, place suggestions) now hold when many requests arrive at the same moment; before, a burst could slip past them.

= 1.3.1 =
* Fix: opening a place from a link or from search now flies the map to it, instead of staying on the world view.
* Fix: a place's actions (I go here, Directions, Website, Call) look like buttons again.

= 1.3.0 =
* New: Places (off until you switch it on in Settings → Features). A list and a map of meetup spots, partners with a member perk, and venues: "Near me", directions in the phone's maps app, website and call buttons, and "I go here" with the members who go there. Pins close together merge into a bubble with a count. A place without a photo shows a small map of its spot.
* New: admins and moderators add places; members suggest them, and admins approve suggestions right in the list. An address is found on the map once, when the place is saved, and the pin can be dragged to the exact spot.
* New: search finds places too.
* Places uses OpenStreetMap for the map and the address lookup, with no API keys; see External services.

= 1.2.2 =
* The header spans the full width: logo and search at the left edge, the icons at the right, the tabs centred between them. Below 1200px wide the search box becomes a button, so it never crowds the tabs.

= 1.2.1 =
* "Built by MemBuild" at the foot of the Community pages in wp-admin and of the community's Settings page (admins only; members don't see it).

= 1.2.0 =
* New: search. A box at the top finds members, posts, comments, courses and lessons as you type, with a results page for each kind. It follows the Classroom's access rules: locked courses show their lesson titles with the lock but never their text, courses hidden when locked don't appear, and private messages are never searched. Switch it off in Settings → Features.
* New: a full-text search index on posts and comments, added in the background after updating.
* The copyright notice is now in every file.

= 1.1.0 =
* New: a one-time question on the Community overview (what your community is about, and how big you expect it to be), with an optional "Share anonymous usage with MemBuild".
* New: a weekly anonymous report to MemBuild, so we can count active installs: a random ID and version numbers, nothing about your site or members. Sharing usage adds features and rough counts. See External services, and Community settings → Advanced to see exactly what's sent or delete it.
* Fix: the lock on a course cover now sits in the corner instead of over the title.

= 1.0.0 =
* First release: feed, reels, stories, courses, levels and leaderboard, private messages (encrypted at rest), moderation, the community's own login and sign-up pages, and updates from GitHub releases.
