<img src=".github/images/logo.svg" width="64" alt="Hudoo Dolphin Tracker logo">

# Hudoo Dolphin Tracker

[简体中文](README.zh-CN.md)

A self-hosted WordPress plugin that shows which channel, ad or page each form inquiry came from. It is made for B2B and export websites, where the goal is inquiries and not page views.

![Overview with sample data](.github/images/overview.webp)

## What it does

- **Inquiry sources.** Each form inquiry is saved with its channel, campaign, landing page and the pages viewed before it.
- **Inquiry grading.** Mark inquiries as UQL, AQL, MQL, SQL or won, and compare channels by the quality of their inquiries.
- **AI assistants as a channel.** Visits from ChatGPT, Perplexity, Gemini and others are counted separately.
- **Link builder.** Make tagged campaign links and QR codes.
- **Contact clicks.** WhatsApp, email, phone and quote buttons, file downloads and outbound links.
- **English and Chinese admin screens.**

Contact Form 7, WPForms and Jetpack contact forms are connected automatically.

![Inquiry list with sample data](.github/images/leads.webp)

## Install

Requires WordPress 6.5 and PHP 8.1 or later.

1. Download [hudoo-dolphin-tracker.zip](https://github.com/hudootech/hudoo-dolphin-tracker/releases/latest/download/hudoo-dolphin-tracker.zip).
2. In your WordPress admin, go to Plugins > Add New Plugin > Upload Plugin and choose the file.
3. Activate the plugin.

No account, key or configuration is needed. It is also available in the WordPress.org plugin directory: https://wordpress.org/plugins/hudoo-dolphin-tracker/

## Privacy

- The plugin contacts no outside service. All data stays in your own WordPress database.
- It does not store what visitors type into forms.
- Visitor IP recording is off by default. If you turn it on, IP addresses are deleted after 90 days.
- By default, visitors in European time zones are not tracked, and no consent banner is shown. You can change both in Health & settings.

The full list of recorded data is in [readme.txt](readme.txt).

## Good to know

- All days and times in the reports use Beijing time (UTC+8).
- Code comments are in Chinese. Questions in English are welcome.

## Questions and bugs

Open an issue in this repository. Please leave out personal data, such as the names, email addresses or IP addresses of your visitors.

## License

[GPL v2 or later](LICENSE). The bundled fonts are under the [SIL Open Font License](assets/fonts-OFL.txt).

Made by [Hudoo-Tech](https://www.hudoo-tech.com/).
