=== Migrate Off Elementor ===
Contributors: shadim
Tags: gutenberg, migration, conversion, blocks
Requires at least: 6.7
Tested up to: 7.1
Stable tag: 1.2.2
Requires PHP: 7.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Turn your Elementor pages into the built-in WordPress editor automatically — in bulk, page by page.

== Description ==

Migrate Off Elementor converts Elementor pages into native WordPress blocks, in bulk or one page at a time, so you do not have to rebuild them by hand.

It reads the Elementor data already stored on each page, rebuilds the layout with standard WordPress blocks plus a few of its own, carries over colors, fonts and spacing, and saves the result as a new page. The original is left in place, so you can compare the two and switch over when you are ready. Elementor does not need to be active for a conversion to run.

= What it can convert =

**Content:** headings, text, images, galleries and carousels, buttons, videos, icons, spacers, dividers, Google Maps, and shortcodes.

**Interactive elements:** accordions, toggles, tabs (including nested ones), counters, and progress bars.

**Boxes and lists:** icon boxes, image boxes, icon lists, call-to-action boxes, testimonials and testimonial carousels, and social icons.

**Forms and site parts:** contact and search forms, navigation menus, the site logo, and post/blog listings.

**WooCommerce:** product grids, cart, checkout, mini-cart, product categories, store notices, "my account", and add-to-cart.

HTML widgets, menu anchors, Template widgets, global widgets and the Elementor 4 heading, paragraph, button, image, divider and video elements are converted too. A widget the plugin has no block for keeps its text, links and images as plain headings, paragraphs, buttons and images, with a note only editors see, and is flagged in the Conversion Log. Its layout and behaviour are not carried over, so rebuild that part of the page with blocks.

= What a conversion changes on your site =

Converted pages are saved as brand-new pages, and your Elementor originals are never deleted or edited. Some optional steps in the Conversion Wizard do change site-wide settings, so they are listed here in full:

* **Theme install.** If you choose a block theme in the wizard's theme step that is not installed, the plugin downloads and installs it from WordPress.org. It only runs if your account may install themes.
* **Theme switch.** If you choose a theme other than the active one, the plugin switches the site's active theme when the run starts. That changes how the whole site looks to visitors, not only the converted pages.
* **Additional CSS is merged.** When the theme is switched, the previous theme's Additional CSS is appended to the new theme's Additional CSS, marked with a "Migrated from" comment. It is on by default, you can turn it off in the wizard, and it always runs in automatic mode.
* **Template parts.** Converted Elementor headers and footers are saved as block template parts. They only take the place of a block theme's own header and footer, across the whole site, when "Replace the theme's header and footer" is ticked on the Header & Footer step. It is ticked by default when the run switches theme and unticked when you keep the current theme. A template part that already exists is rewritten only with the "overwrite" conflict option.

Choosing "Keep current theme" in the theme step skips the theme install, the theme switch and the Additional CSS merge, and leaves the theme's own header and footer in place unless you tick the option above.

= What to expect =

Most pages land very close to the original straight away. Elementor and the block editor handle layout and styling differently, so some things are approximated rather than copied one to one, mostly on busier and highly customised designs. The Conversion Log lists, page by page, what converted cleanly and what is worth a look, and because the result is ordinary block content you fix anything in the editor you already know. Specifically:

* Complex pages usually need a few small tweaks after conversion.
* Elementor Pro and third-party widgets the plugin does not support keep their text, links and images as plain blocks and are flagged in the Conversion Log. Their layout and behaviour are not carried over and need rebuilding with blocks.
* Motion effects, some pop-ups, and similar builder-only extras may not carry across and can need rebuilding with block tools.
* Global Elementor styles (theme-wide colors and fonts set in Elementor) are matched as closely as possible but may need a final check against your theme.

== Installation ==

1. In your dashboard, go to **Plugins > Add New**, search for this plugin, and click **Install Now** - or upload the ZIP under **Plugins > Add New > Upload Plugin**.
2. Click **Activate**.
3. A new **Migrate Off Elementor** menu appears in your sidebar.
4. (Recommended) Open **Settings** first and set the page width to match your Elementor design.
5. Open **Conversion Wizard**, pick a page, and convert it.

Back up your site, or work on a staging copy, before your first run: the wizard's theme step can install a theme, switch the active theme and merge Additional CSS.

== Frequently Asked Questions ==

= Does Elementor need to stay installed after I convert? =

No. Elementor only needs to have built the pages in the first place. Once a page is converted to blocks you can switch Elementor off.

= Will it delete or change my original Elementor pages? =

No. The converted version is always a brand-new page and the original is left untouched. Site-wide settings are a separate matter: see "What a conversion changes on your site" above.

= Do I need to install any other plugin for it to work? =

No. Conversion targets the blocks already in WordPress plus the plugin's own built-in ones, so there is no extra block library to install.

= Does it work with WooCommerce stores? =

Yes. Common WooCommerce elements (product grids, cart, checkout, mini-cart, categories, notices, my-account, and add-to-cart) are converted into their WooCommerce block versions.

= Do I need to pay for anything or get an "API key"? =

No — the conversion is completely free and runs entirely on your own site, and no account is required.

One optional key exists: Settings > Integrations has a field for a Google Maps API key. Leave it empty (the default) and converted Map blocks keep using the keyless Google Maps embed, exactly as before. Fill it in and Map blocks are rendered through the Google Maps Embed API on your own Google account instead. It changes nothing else, it is applied when a page is rendered rather than saved into your pages, and clearing it puts every map straight back to the keyless embed.

= Will it work with my theme? =

Yes. Converted pages use standard WordPress blocks, so they work with any modern block-friendly theme. The wizard's theme step reports what your current theme supports, and can install and switch to a block theme if you ask it to.

= Is any of my data sent to outside services? =

The conversion itself runs entirely on your own site. A few optional features do connect to outside services (any Google fonts, maps and YouTube, Vimeo, Dailymotion or VideoPress videos your page already used, and sending feedback if you choose to). Each one is explained in full in the **External services** section below, and the feedback feature only ever runs when you choose to start it.

== External services ==

This plugin can connect to the third-party services listed below. The feedback service is only contacted from the admin area, as part of an action you explicitly start (submitting feedback). The WordPress.org themes API is only contacted from the Conversion Wizard. The others load only when a converted page that uses those features is viewed, or while a Map block is open in the block editor.

= Feedback service =

Used only if you choose to send feedback about a conversion to the plugin developer. It is never sent automatically; submission requires your explicit consent on the feedback screen.

When you submit feedback, the plugin sends a feedback package to https://block-shift.com/wp-json/etg-feedback/v1/submit, authenticated with a per-site client ID/secret generated and stored on your site. The package contains: environment data (site domain, a hashed site URL, plugin/WordPress/PHP versions, active theme, locale), your browser/screen details, the conversion run data and summary, your rating and notes, and, for the pages you select, the original Elementor page data and the converted page content. Page content is sent as-is: it is not anonymised or filtered, so it may contain personal data if the page does.

This service is operated by Progressus. Privacy policy: https://progressus.io/privacy-policy

= Google Fonts =

Converted pages may reuse web fonts from the original Elementor design. When such a page is viewed, the visitor's browser loads those fonts from Google Fonts (https://fonts.googleapis.com and https://fonts.gstatic.com).

This service is provided by Google. Terms: https://policies.google.com/terms — Privacy policy: https://policies.google.com/privacy

= Embedded maps and videos =

If a converted page contains a map or video, the page embeds it from the service the original Elementor page used: Google Maps (https://maps.google.com), YouTube (https://www.youtube.com), Vimeo (https://vimeo.com), Dailymotion (https://www.dailymotion.com) or VideoPress (https://videopress.com). A video the Elementor page loaded from an external file address is loaded from that same address. These embeds load when such a page is viewed, and also in the block editor while a Map block is open, so that you can see a preview of the map you are editing. In the editor the preview is rebuilt once you stop typing, not on every keystroke.

A Google Maps embed is a page served by Google inside an iframe. Once it loads, Google's own code in that iframe fetches map tiles and its supporting resources from further Google hosts: https://www.google.com, https://maps.googleapis.com, https://places.googleapis.com, https://maps.gstatic.com, https://fonts.googleapis.com and https://fonts.gstatic.com. The plugin sends Google only the address or the coordinates stored in the block, plus the zoom level.

Google Maps and YouTube are provided by Google. Terms: https://policies.google.com/terms and https://www.youtube.com/t/terms — Privacy policy: https://policies.google.com/privacy

Vimeo is provided by Vimeo. Terms: https://vimeo.com/terms — Privacy policy: https://vimeo.com/privacy

Dailymotion is provided by Dailymotion. Terms: https://legal.dailymotion.com/en/terms-of-use/ — Privacy policy: https://legal.dailymotion.com/en/privacy-policy/

VideoPress is provided by Automattic. Terms: https://wordpress.com/tos/ — Privacy policy: https://automattic.com/privacy/

= WordPress.org themes =

When you open the Conversion Wizard and one of the block themes it suggests (Twenty Twenty-Five, Twenty Twenty-Four) is not installed, the plugin asks the WordPress.org themes API (https://api.wordpress.org) for that theme's screenshot so the theme step can show it. Only the theme's name is sent. If you then choose that theme, it is downloaded and installed from WordPress.org.

Provided by WordPress.org. Privacy policy: https://wordpress.org/about/privacy/

= Google Maps Embed API =

Only used if you enter a Google Maps API key in Settings > Integrations. There is no key by default and this service is not contacted until you set one.

With a key set, Map blocks are embedded from the Google Maps Embed API (https://www.google.com/maps/embed/v1/place) instead of the keyless Google Maps embed, both on the public page and in the block editor preview. The plugin sends Google your API key, the address or coordinates stored in the block, and the zoom level.

Provided by Google. Terms: https://policies.google.com/terms and https://cloud.google.com/maps-platform/terms — Privacy policy: https://policies.google.com/privacy

== Source code ==

Development happens in the open at https://github.com/Progressus-io/elementor-to-gutenberg, which holds the uncompressed sources for everything the plugin builds, including the JavaScript and SCSS behind every block under src/. Released ZIPs are built from it with `npm run build`.

Two third-party libraries ship in compressed form:

* Swiper 11.2.10 (MIT), at assets/vendor/swiper/. Source: https://github.com/nolimits4web/swiper/releases/tag/v11.2.10
* Font Awesome Free 6.5.0 (icons CC BY 4.0, fonts SIL OFL 1.1, code MIT), at assets/vendor/fontawesome/. Source: https://github.com/FortAwesome/Font-Awesome/releases/tag/6.5.0

Lucide line icons (ISC) are inlined uncompressed in assets/js/pgs-icons.js. Source: https://github.com/lucide-icons/lucide

== Screenshots ==

1. Choose a conversion mode - convert every Elementor page automatically, or hand-pick pages for a staged migration.
2. Check theme compatibility - keep your current theme or switch to a compatible block theme before converting.
3. Convert your Elementor header and footer templates and set the defaults used after conversion.
4. Select the exact pages and templates to convert, with a per-item compatibility check.
5. Review the full plan - scope, theme, templates and conflicts - before anything changes on your site.
6. Track progress and see a per-page summary of what converted, what was skipped, and any errors.

== Changelog ==

= 1.2.2 =
* Fix: Contact forms on converted pages now send even when the page is served from a page cache.
* Fix: Converted pages keep the page layout you set in your theme, such as full width or a hidden title, and keep using your classic theme's own page template.
* Fix: Margin and padding set on headings and text in Elementor now carry over to the converted page.
* Fix: Buttons keep their background colour when only their text colour comes from your Elementor global colours.
* Fix: Icon box titles and descriptions keep their font, size and style.
* Fix: Content inside a vertically centred section now keeps its full width.
* Tweak: The Conversion Wizard's duplicate option now names the "(Gutenberg)" suffix that converted copies actually get.

= 1.2.1 =
* Add: The Conversion Wizard now opens with a "Before you start" screen that recommends testing on a staging site, lists what can change on your site, and asks whether the site is staging or production before you continue.

= 1.2.0 =
* Add: Videos from your Media Library, YouTube, Vimeo, Dailymotion and VideoPress now convert.
* Add: The HTML widget, menu anchors, Template widgets and global widgets now convert.
* Add: Widgets the plugin cannot convert keep their text, links and images instead of disappearing.
* Add: Contact forms now support dropdowns, radio buttons, checkboxes, hidden fields and multi-step forms.
* Add: Contact forms are now protected against spam.
* Add: "Hide on desktop, tablet and mobile" settings now carry over.
* Add: The Conversion Wizard can convert again the pages converted by an older version of the plugin.
* Add: The Conversion Wizard warns you that switching theme changes your whole site, and that headers and footers you did not convert will stop showing.
* Fix: Draft, private, password-protected and scheduled pages stay that way after you convert them.
* Fix: Nested tabs now keep their titles and content.
* Fix: Accordions, nested accordions, the Pro gallery, menus with sub-menus and linked headings now convert correctly.
* Fix: Page-wide fonts and colours from Elementor now apply to converted pages.
* Fix: The wizard no longer switches or installs a theme when nothing is selected to convert.
* Fix: Icons, counters, progress bars, image boxes, calls to action and testimonials no longer show an "invalid content" warning in the block editor.
* Fix: Your theme's header and footer are replaced only when you choose that option in the wizard, and the wizard tells you if one could not be replaced.
* Fix: Icon lists and shortcodes can no longer add unsafe code to a page, and feedback can only be sent about your own conversions.
* Fix: The plugin's styles and scripts now load only on converted pages.
* Fix: The Conversion Wizard now labels classic themes as "Classic theme" instead of "Block theme".
* Tweak: The conversion log now warns you when a widget loses content or a Template widget cannot be read.

= 1.1.0 =
* Improve: Converted pages now closely match the original Elementor design - row/column layout, vertical alignment, spacing and section widths all follow the original.
* Improve: Section and container backgrounds now carry over, including overlays and colours taken from your theme or Elementor palette.
* Fix: Background and content images reuse the image already in your Media Library instead of downloading a fresh copy each time or linking back to the old site.
* Improve: Images keep their set size and alignment.
* Improve: Icon boxes, buttons, headings, image boxes, galleries, social icons, testimonials, menus and the site logo convert more faithfully - size, padding, colours and fonts now follow the original.
* Add: Headers and footers built with Elementor's Header & Footer widgets now convert.
* Fix: Converted pages use your theme's full-width layout where the original was full width, and no longer scroll sideways.
* Improve: Converted pages no longer load any Elementor stylesheets or scripts, so they are lighter and faster.
* Fix: Converted pages now open cleanly in the WordPress block editor - blocks no longer show an "unexpected or invalid content" warning, so you can edit a converted page like any other.
* Fix: An icon box now keeps its original heading level instead of always becoming an H3.

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 1.2.2 =
Contact forms on converted pages now work on sites with a page cache, and converted pages keep more of the original layout and styling. Pages you already converted do not change until you convert them again.

= 1.2.1 =
The Conversion Wizard now starts with a screen that explains what can change on your site and recommends testing on a staging site first.

= 1.2.0 =
More Elementor widgets now convert, and converted pages stay as private as the original. Pages converted with an older version do not change on their own: re-convert them from the Conversion Wizard with the option to convert again pages made by an older version.

= 1.1.0 =
Converted pages now match their Elementor originals far more closely and open cleanly in the block editor. Existing converted pages are unaffected until you convert again.

= 1.0.0 =
Initial release.
