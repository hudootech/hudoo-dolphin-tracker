<img src=".github/images/logo.svg" width="64" alt="海豚探针 logo">

# 海豚探针（Hudoo Dolphin Tracker）

[English](README.md)

装在你自己网站里的 WordPress 统计插件，看清每条询盘是哪个渠道、哪条广告、哪个页面带来的。适合以询盘为目标的 B2B 和外贸网站。

![概览，图中是演示数据](.github/images/overview.webp)

## 能做什么

- **询盘来源**：每条表单询盘都记下渠道、广告系列、落地页和提交前看过的页面。
- **询盘分级**：把询盘标成 UQL、AQL、MQL、SQL 或成交，按询盘质量比较渠道。
- **AI 助手单独算一个渠道**：ChatGPT、Perplexity、Gemini 等带来的访问单独统计。
- **链接生成器**：生成带标记的推广链接和二维码。
- **联系动作**：WhatsApp、邮箱、电话、询价按钮的点击，文件下载和站外点击。
- **后台有中文和英文。**

自动对接 Contact Form 7、WPForms 和 Jetpack 联系表单。

![询盘列表，图中是演示数据](.github/images/leads.webp)

## 安装

需要 WordPress 6.5 以上、PHP 8.1 以上。

1. 下载 [hudoo-dolphin-tracker.zip](https://github.com/hudootech/hudoo-dolphin-tracker/releases/latest/download/hudoo-dolphin-tracker.zip)。
2. 在网站后台打开「插件」→「安装新插件」→「上传插件」，选这个文件。
3. 启用插件。

不用注册账号，也不用配置。也可以在 WordPress.org 插件目录安装：https://wordpress.org/plugins/hudoo-dolphin-tracker/

## 隐私

- 插件不连接任何外部服务，数据都存在你自己网站的数据库里。
- 不存访客在表单里填的内容。
- 默认不记录访客 IP。打开以后，存下的 IP 满 90 天自动删除。
- 默认不统计欧洲时区的访客，也不显示同意弹窗。这两项都可以在「体检与设置」里改。

记录哪些数据，完整清单见 [readme.txt](readme.txt)（英文）。

## 使用前知道

报表里的日期和时间都是北京时间。

## 提问和反馈

在这个仓库里提 Issue。请不要写访客的姓名、邮箱、IP 等个人信息。

## 许可

[GPL v2 或更高版本](LICENSE)。自带的字体使用 [SIL 开放字体许可](assets/fonts-OFL.txt)。

由[互旦科技](https://www.hudoo-tech.com/)制作。
