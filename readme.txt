=== AgentryPoint ===
Contributors: agentrypoint
Tags: woocommerce, ai, robots.txt, structured data, checkout
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

AI agent readiness for WooCommerce: can AI shopping agents buy from your store? Check it here, test it from outside for free.

== Description ==

People now ask an AI assistant to find a product, compare prices and start a purchase for them. This plugin shows what your store says to those agents, and what they can read on it.

It has three parts. The first needs no account and sends nothing to any outside service. The second needs no account either: it runs the free checks of agentrypoint.com from this screen. The third is optional and uses a free AgentryPoint account.

= Readiness: free, no account, nothing sent anywhere =

Press "Check this store" and the plugin looks, from your own server, at:

* **robots.txt.** For each of nine AI agents (shopping agents acting for a person, AI search crawlers and model-training crawlers), whether your robots.txt lets it in, asks it to stay out, or has no rule for it, on the home page, one product page, the basket and the checkout.
* **Product data.** The page of your newest published product: whether it carries Product structured data (JSON-LD) with a name, a price and currency, availability, a picture, an identifier (SKU, GTIN or MPN) and a description.
* **The WooCommerce Store API.** Whether it answers with JSON.
* **The sitemap.** Whether one is named in robots.txt, or WordPress's own sitemap answers.
* **Settings.** "Discourage search engines", WooCommerce's coming-soon mode, guest checkout, and whether the site is served over https.

Each finding has a status shown as an icon and a word (Passed, Needs attention, Problem, For information), one sentence on what was found and one on what to change and where. The headline is a count, such as "6 of 8 checks passed". There is no score and no grade.

The plugin works without WooCommerce: the checks that need it say they were skipped.

**What this check cannot see.** Its requests come from the store's own server, so a firewall or bot protection in front of the store is not seen by it. The two free checks below look from outside.

= From outside: free, no account =

The same two free checks as on agentrypoint.com, run from the plugin's "From outside" tab. They look at the store from the internet, as an AI agent does, so they see a firewall, a CDN or bot protection that the Readiness check cannot.

* **How the store answers AI agents.** One page of your choice (the home page, the newest product page, the basket or the checkout) is asked for as ChatGPT, OpenAI's search crawler, Perplexity and AgentryPoint, and as an ordinary browser to compare. For each you see whether it was let in, challenged or refused, by whose bot protection when its page says so, and what your robots.txt asks of it. Takes about ten seconds.
* **Free test.** One AI agent starts on your home page, finds a product that is in stock, adds one to the basket and opens the basket. It stops before the checkout and never pays. You see whether it got there and, if not, where it stopped, why, and what to change; every step, with its pictures, is on agentrypoint.com. Takes a few minutes.

Each runs only when you press its button. Free checks are limited per store and per network each day. They need the store on a public https address.

To show that a request is really from your store, and so that nobody can aim these checks at somebody else's store, the plugin keeps a one-off code for five minutes while it asks, and serves it at a REST address of your site (`/wp-json/agentrypoint/v1/proof`). AgentryPoint reads it there and compares. At any other time that address answers with nothing.

= Agent tests: optional, needs a free AgentryPoint account =

An agent test has a real AI agent try a journey on your store from outside, such as finding a product and reaching the checkout, several times over. You see how many runs passed for each agent, and why the others failed.

To use it you create an AgentryPoint account, verify that the store is yours (the plugin can add the verification tag to your home page), paste an API key, choose a journey and press "Run a check". You can also have a check run after plugin, theme or WordPress updates; that is off unless you switch it on.

With that switched on, the plugin counts, month by month, the re-tests it started after updates and what each came to when the plugin last read it: passed every run, found a failure, no full result, or result not read. The "After updates" card shows the count for up to the last six months, and a line for last month and for this month that you can copy into a monthly report, such as the one a care plan sends. The count is kept in your site's database and is sent nowhere.

Nothing is sent to the service until you save an API key and press a button. See "External services" below for exactly what is sent.

= What this plugin does not do =

* It does not change your robots.txt, your product pages or any setting. It reports; you decide.
* It does not track you or your visitors, and loads no script, style, font or image from another site.
* It shows no notices outside its own screen and its dashboard widget.

== External services ==

**The Readiness check uses no external service.** It requests pages of your own site (robots.txt, a product page, the Store API, the sitemap) from your own server.

**The free checks on the "From outside" tab use the AgentryPoint website** (https://agentrypoint.com), the same free checks its pages offer. They are used only at these moments:

* **When you press "Check from outside":** a request to check one page. Sent: the address of the page you chose on your store, the address of your store's proof route, and a one-off code. AgentryPoint then reads the code from your store, asks for the page as each agent and as an ordinary browser, and reads your robots.txt. The answer is shown to you and kept in your site's database. AgentryPoint keeps no result of this check: for the daily limits it records the store's host, a keyed hash of your server's network address and the time, and deletes them within two days.
* **When you press "Start the free test":** a request to start a test. Sent: your store's home address, the address of its proof route and a one-off code. AgentryPoint reads the code from your store, then an AI agent visits your store over the internet as any visitor does. AgentryPoint keeps the test's steps and pictures, reachable by anyone who has the test's link, as with a free test started on its website.
* **While a free test you started is running and the "From outside" tab is open** (every 5 seconds, for at most 15 minutes), or when you press "Read progress now": a request for the test's progress. Sent: the test's id.

For the daily limits, AgentryPoint counts these requests by your server's network address, which it keeps only as a keyed hash.

**Agent tests use the AgentryPoint service** (https://app.agentrypoint.com), which runs the agents and keeps the results. It is used only if you save an API key, and only at these moments:

* **When you press "Save the key and read my journeys" or "Refresh the list":** a request for the list of your journeys. Sent: your API key.
* **When you press "Run a check"**, or after an update finishes if you have switched on "Run a check after plugin, theme or WordPress updates": a request to start a check. Sent: your API key and the id of the journey you chose.
* **While a check you started is queued or running and the Agent tests screen is open** (every 5 seconds, for at most 15 minutes), or when you press "Read progress now": a request for that check's progress. Sent: your API key and the check's id.

Every request to the website or the service also carries what any web request carries: your server's IP address and a User-Agent naming this plugin and its version. Nothing about your visitors, customers, orders or products is sent, and the plugin sends no usage data.

The agents then visit your store over the internet as any visitor does; that is the service's work, described in its terms.

The verification tag the plugin can add to your home page (`<meta name="agentrypoint-verification" ...>`) is read by the service when you press "Check now" in its dashboard. The plugin sends nothing for it.

The screen also has ordinary links to agentrypoint.com and app.agentrypoint.com. They open in a new tab and nothing is sent unless you follow one. The "Create a free account" link carries your site's host name, so the sign-up form can be filled in with it.

The service is provided by AgentryPoint: [terms of use](https://agentrypoint.com/terms/), [privacy notice](https://agentrypoint.com/privacy/).

== Installation ==

1. In WordPress, go to Plugins, Add New, search for "AgentryPoint", and press Install Now, then Activate. Or upload the plugin's folder to `/wp-content/plugins/` and activate it on the Plugins screen.
2. Open AgentryPoint in the admin menu.
3. Press "Check this store".
4. Open the "From outside" tab to check the store from the internet and run the free test.
5. Optional: open the "Agent tests" tab and follow its five steps.

== Frequently Asked Questions ==

= Do I need an account? =

Not for the Readiness check, and not for the two free checks on the "From outside" tab. Agent tests need a free AgentryPoint account.

= What is the difference between the free test and agent tests? =

The free test is one run of one agent, from your home page to the basket, a few times a day. Agent tests run the journeys you set up (as far as the checkout, a search, a guest checkout), with several agents and several runs each, keep a history, and can run after updates.

= Does the Readiness check send anything to AgentryPoint or anyone else? =

No. It requests pages of your own site from your own server, and stores the result in your site's database.

= Does it need WooCommerce? =

No. Without WooCommerce it checks robots.txt for the home page, the sitemap and the WordPress settings, and says that the WooCommerce checks were skipped.

= The check passed, but an agent still cannot get in. Why? =

The Readiness check runs on your own server. A firewall, a CDN or a bot-protection service in front of your store can turn an agent away before WordPress is reached, and that check cannot see it. The checks on the "From outside" tab can: run them.

= Why does the plugin add a public REST route? =

`/wp-json/agentrypoint/v1/proof` is how AgentryPoint confirms that a free check comes from your store. It answers with a one-off code only in the five minutes after an administrator presses "Check from outside" or "Start the free test" (the code is removed as soon as the answer arrives), and with nothing at any other time.

= Does "asks it to stay out" mean the agent is blocked? =

No. robots.txt is a request. The plugin reports what your robots.txt says to each agent by name; whether an agent follows it is the agent's choice.

= Which agents does it look for? =

ChatGPT-User, Claude-User and Perplexity-User (acting for a person); OAI-SearchBot, Claude-SearchBot and PerplexityBot (AI search); GPTBot, ClaudeBot and Google-Extended (model training). A rule against a training crawler is reported for information and is never counted as a fault: that is your choice to make.

= Is the model-training finding counted? =

No. Findings marked "For information" are not in the count.

= Where is my API key kept? =

In your site's database, in an option that is not loaded on every page. It is never shown again after you save it (only its first 12 characters), never given to a script in the browser and never written to a log. It is sent only to the AgentryPoint service, over https. Anyone who can read your database can read it, as with any plugin's stored key; you can revoke a key in the AgentryPoint dashboard at any time.

= Is the verification token a secret? =

No. It is printed in the head of your home page for the service to read.

= What does the monthly count of re-tests count? =

Each check the plugin started by itself after an update, under the month it was started in, by your site's time zone. It counts re-tests, not updates: a check starts two minutes after an update finishes and at most once an hour, so several updates can share one re-test, and WordPress also treats a new install and a translation update as an update. Checks you start yourself are not counted, and nor is anything from before version 1.1.0.

A result is counted as the plugin last read it. It reads the latest check while the Agent tests tab is open and that check is going, or when you press "Read progress now", so open that tab after an update to have the result of the re-test counted. A re-test it did not read to its end is counted under "Result not read"; the plugin does not guess. One that ended with no failed run, but without a verdict on every run, is counted under "No full result". Thirteen months are kept.

= What does a check cost? =

Each check uses runs from your plan's monthly allowance. The plans are described at https://agentrypoint.com/pricing/.

= What is removed when I delete the plugin? =

Everything it stored: the last readiness result, the last check from outside, the last free test, the verification token, the API key, your settings, the list of journeys, the last five checks, the monthly count of re-tests after updates, and its scheduled event. Your AgentryPoint account is not touched.

= Can I point the plugin at another address? =

Developers can define the constants `AGENTRYPOINT_APP_URL` (the service) and `AGENTRYPOINT_SITE_URL` (the website, for the free checks) in `wp-config.php`. Each must be an https address (http is accepted only for localhost and 127.0.0.1, for testing).

== Screenshots ==

1. The Readiness tab: the count, the findings in groups, and what robots.txt says to each agent.
2. The Agent tests tab: the five steps of setting up.
3. A finished check, with example data: how many runs passed for each agent, and why the others failed.
4. The dashboard widget.
5. The From outside tab, with example data: how the store answered each AI agent, and a free test that did not reach the basket.

== Changelog ==

= 1.1.0 =
* New: a monthly count of the re-tests started after updates, on the "After updates" card of the Agent tests tab. For up to the last six months it shows how many were started and what they came to when last read: passed every run, found a failure, no full result, or result not read. Thirteen months are kept.
* New: a line for last month and one for this month, each with a "Copy" button, to paste into a monthly report.
* The dashboard widget says how often the store has been re-tested after updates this month, once it has been.
* Nothing new is sent anywhere. The count is made from what the plugin already reads, is kept in your site's database, and is removed when the plugin is deleted.

= 1.0.0 =
* First release: the Readiness check, the free checks from outside (access check and free test), Agent tests with the AgentryPoint service, and the dashboard widget.

== Upgrade Notice ==

= 1.1.0 =
Adds a monthly count of re-tests after updates and a line to copy into a monthly report. Counting starts with this version. Nothing new is sent anywhere.

= 1.0.0 =
First release.
