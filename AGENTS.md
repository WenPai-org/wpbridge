# 文派云桥（WPBridge）代理执行契约

- 仓元真源：`wenpai-plugin.json`（`slug=wpbridge` / `channel=wenpai` / `multisite_profile=M1`）
- 品牌与文档链接：插件内所有面向用户的文档与帮助链接统一指向 `https://wpcy.com/document`（写作源在 `docs.cocobook.com`，经 `wpdocs` 渲染至 `wpcy.com`）；产品主页为 `https://wpcy.com/bridge`。
- 统一验证入口：
  - `bash scripts/gate.sh lint`
  - `bash scripts/gate.sh test`
  - `bash scripts/gate.sh package`
  - `bash scripts/gate.sh verify-all`
- 结构与工程红线：
  - 单业务 PHP 文件 `<=500L`，严禁在常规 `admin_init` 或渲染钩子发起同步外部 HTTP 请求。
  - 严禁修改 `lib/wenpai-admin-ui/`，保持 `VENDOR_MANIFEST.sha256` 校验 100% 完整。
  - 严禁暂存 `.codegraph/`、`vendor/`、`node_modules/`、`build/`、`dist/` 或 `__pycache__/`。
  - 多站点配置读写遵循 `MultisiteOptionStore`，凭据导出与诊断输出必须严格脱敏。
- 仓库专项红线：严禁暂存 `.codegraph/` 索引目录；保持云桥核心自更新链路、Ed25519 签名校验、SSRF 防护与 Zip Slip 校验完整无损。
