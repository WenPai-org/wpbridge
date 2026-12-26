<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset=".wordpress-org/og-1200x630-dark.png">
    <source media="(prefers-color-scheme: light)" srcset=".wordpress-org/og-1200x630.png">
    <img alt="文派云桥（WPBridge）" src=".wordpress-org/og-1200x630.png" width="100%">
  </picture>
</p>

# 文派云桥（WPBridge）

WordPress 外部更新源路由与商业授权分发桥接插件，兼容自托管更新渠道、Git 仓库发布、FAIR 协议源与文派集市更新。

文派云桥（WPBridge）将开源镜像、自定义更新源与商业商城授权更新整合进统一后台，让站点管理员按单个插件或主题灵活指定更新通道，同时保障下载校验与升级回滚安全。

## 1.4.0 核心能力

- **外部更新源注册与按扩展分流**：支持统一接入自定义 JSON/ZIP 更新源、GitHub / GitLab / Gitee / FeiCode 仓库发布、FAIR / AspireCloud / ArkPress / PUC 协议源以及文派更新渠道，可按单个插件或主题设定优先更新源并支持故障降级。
- **Ed25519 签名校验与安全边界**：内置更新包 Ed25519 签名与密钥环验证、出站请求公共 DNS 校验与防 SSRF 重定向检查、防 Zip Slip 解压防护，以及加密存储与密钥轮换机制。
- **版本锁定与原子快照回滚**：支持为指定插件或主题锁定版本，防止意外跨大版本覆盖；更新前自动创建本地快照备份，若目录替换失败自动原子恢复，避免半升级导致站点异常。
- **商业更新源与文派叶子凭据协同**：支持连接 WooCommerce API Manager、JSON 商城与自动匹配渠道，并可与文派叶子（WPCY.COM）站点通行证协同解锁 FAIR 与云端源；所有本地更新源管理能力均免费开放，无付费分级限制。
- **WP-CLI、REST 与健康诊断**：内置 `wp bridge` 命令行工具（支持更新源增删启停、更新检查、缓存管理、环境诊断与配置导入导出）、可选 REST API、WordPress 站点健康检查、WordPress 6.9+ `wpbridge/status` Ability 与多站点独立配置存储。

## 界面预览

![文派云桥概览工作台](.wordpress-org/screenshot-1.png)

## 运行环境

- **WordPress**：6.2 及以上（已测试至 WordPress 7.2）
- **PHP**：7.4 及以上（`Requires PHP: 7.4`）

## 安装与在线试用

### 安装插件

1. 从发布渠道或文派云桥（`updates.wenpai.net`）获取 `wpbridge` 发布 ZIP 包。
2. 在 WordPress 后台进入「插件 → 安装新插件 → 上传插件」上传并启用，或解压至 `wp-content/plugins/wpbridge/` 目录后在后台启用。
3. 在管理后台打开「文派云桥」页面，添加受信任的更新源或关联商业商城授权，即可按扩展配置更新路由。

### 浏览器在线试用

无需本地部署，直接在浏览器中启动中文 WordPress 沙盒体验文派云桥 1.4.0：

- [打开 WordPress Playground 在线试用文派云桥](https://play.wenpai.net/playground.html?blueprint-url=https://play.wenpai.net/blueprints/wpbridge.json&brand=wenpai)

## 相关链接

- 产品主页：https://wpcy.com/bridge
- 使用文档：https://wpcy.com/document
- 更新日志：https://wpcy.com/changelog/wpbridge （版本明细见 [CHANGELOG.md](CHANGELOG.md)）
- 社区支持：https://meta.cyberforums.com/c/wenpai/2

## 许可协议

本项目遵循 [GNU General Public License v2.0 或更高版本](LICENSE)（GPL-2.0-or-later）开源发布。

**Copyright © 2026 文派（广州）科技有限公司**。
