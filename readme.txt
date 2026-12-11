=== H6 Extra Email Recipients for WooCommerce ===
Contributors: hutsixdigital
Tags: woocommerce, email, recipients, order emails, cc
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Let customers add extra email addresses to their orders, send each team only the orders that matter to them, and change the addresses after the order.

== Description ==

H6 Extra Email Recipients lets your customers name other people who should hear about their orders, such as a colleague, their accounts team or the person receiving the goods. You choose which emails those people get. It also sends your own staff emails, such as "New order", to the right team: each warehouse can get only the orders for its region.

The addresses can also be changed after the order is placed. Customers can change them when viewing the order in My Account, and staff can change them on the order screen. Every change is noted on the order.

It is built for shop owners, not developers. The settings are written in plain English and a "Try it out" tab shows you exactly who each email would go to for a real order, and why, before anything is sent.

Everything is included. There is no paid version and nothing is locked.

= For your customers =

* Up to 5 extra email addresses, each with your own label
* Shown at checkout, in My Account > Account details and on the customer's profile in wp-admin; each can be switched off
* Remembered on the customer's account and filled in next time
* Choose which customer emails also go to the extra addresses, including emails added by other plugins, such as custom order status emails
* Password, new account and email verification emails only ever go to the account holder

= For your staff =

* Rules for each staff email: "when the order has a product in North, also tell the North warehouse"
* Match by product category (categories inside it count too) or by product (its variations count too)
* A rule with no products or categories applies to every order
* Works for New order, Cancelled order, Failed order, other plugins' staff emails, and the low stock, out of stock and backorder emails

= After the order =

* Customers change or remove the addresses when viewing an order, until the order reaches a status you choose (for example until it is completed)
* "Also use these for my next orders" saves the change on their account too
* Staff change them on the order screen, on both order storage types. "Load billing address" fills them in from the customer's account
* Every change is checked, recorded as a private order note and counts for every email sent after it
* An optional "Extra recipients" column in the orders list, and search by address

== Installation ==

1. Install and activate the plugin. WooCommerce must be active.
2. Go to WooCommerce > H6 Extra Email Recipients.
3. On "Customer addresses", choose how many extra addresses and their labels.
4. On "Emails", switch on the customer emails that should also go to them.
5. On "Staff routing", add rules for your staff emails if you need them.
6. Use "Try it out" to check a real order.

== Frequently Asked Questions ==

= Does it work with the block checkout? =

Not at checkout yet. The extra boxes are added to the classic WooCommerce checkout. If your checkout page uses the newer Checkout block, the settings screen tells you, and you can switch the page back to the classic checkout. Everything else (emails, My Account, editing after the order, staff rules) works either way. (For developers: the classic checkout is the `[woocommerce_checkout]` shortcode.)

= Can customers change the addresses after ordering? =

Yes, if you allow it on the "Orders and editing" tab. Logged-in customers see a "Who else is told about this order" box when they view an order in My Account. They can change their own orders only, and only while the order has a status you have ticked. Guest orders can be changed by staff.

= Can the boxes start empty at checkout instead of showing last time's addresses? =

Yes. On the Customer addresses tab, untick "Fill in saved addresses at checkout". The boxes then always start empty, even for customers with saved addresses, and customers type an address only when they want one for that order.

= Is a newly added address sent the emails already sent? =

No. A change counts for every email sent after it. Nothing is sent to a new address just because it was added.

= How do staff rules match products? =

A rule for a category also matches the categories inside it. A rule for a product also matches its variations, and a variation is in its parent product's categories. If an order has a product that matches, the people in the rule are added to that email.

= Can I check who an email will go to before it is sent? =

Yes. On "Try it out", choose an order and you will see each email, who it goes to and why. You can also download the same list for your latest orders as a spreadsheet.

= Can I check who emails go to from the command line? =

Yes, with WP-CLI: `wp h6eer recipients --last=50 --format=csv` lists who every email would go to for your latest orders, without sending anything. Save it before and after a change and check with `wp h6eer compare before.csv after.csv`.

= Where are the addresses saved? =

On the order and on the customer, under a name you can see and change in "Where the addresses are saved" on the Customer addresses tab. The first extra address is saved as `_h6eer_email_2`, the second as `_h6eer_email_3` and so on. Uninstalling the plugin removes its settings only; the addresses stay on your orders.

= I use H6 Smart Checkout Fields. Will I see two boxes? =

No. If another plugin already shows a checkout box with the same name, this plugin leaves it alone and still saves, remembers and emails the address.

= Is it compatible with WooCommerce's order tables (HPOS)? =

Yes. It works with both the order tables and the older posts storage.

= For developers =

Filters: `h6eer_customer_recipients`, `h6eer_staff_recipients`, `h6eer_emails_allowed`, `h6eer_address_valid`, `h6eer_drop_duplicate_field_copy`, `h6eer_order_number_meta_keys` (where "Try it out" looks for order numbers set by other plugins). Action: `h6eer_order_recipients_changed( $order, $old, $new, $actor )`.

== Screenshots ==

1. Customer addresses: how many extra boxes customers get, and what each one is called.
2. Choosing which customer emails also go to the extra addresses.
3. Staff routing: a New order rule that tells the warehouse about orders with clothing in them.
4. A customer changing the extra addresses on an order in My Account.
5. Try it out: who each email for an order goes to, and why.

== Changelog ==

= 1.0.0 =
* First release.
