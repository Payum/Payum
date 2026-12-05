# Use Payum with an AI coding agent

AI coding agents such as Claude Code, Codex, Cursor and Gemini CLI often get Payum wrong, because what they learned about it comes mostly from 1.x code. Payum publishes agent skills that teach them the 2.x way. A skill is a folder with a `SKILL.md` file of instructions in the open [Agent Skills](https://agentskills.io) format. The agent reads only each skill's name and description at first, and loads the full instructions when your request matches one.

The skills live in the [Payum/agent-skills](https://github.com/Payum/agent-skills) repository. They read the current Payum docs and the installed `payum/core` source while they work, so they keep up with 2.x as it changes.

## Available skills

| Skill | Use it to |
|-------|-----------|
| `payum-install-symfony` | Add payments to a Symfony application that has no Payum yet. It asks what you sell and how, recommends gateway packages, and writes the PayumBundle config, entities, migration, checkout and "payment done" controllers, status handling and tests in your app's own style. |
| `payum-create-gateway` | Build a new 2.x gateway for a payment provider from that provider's API docs: the gateway class, config, handlers, webhooks, templates, middleware and tests. |
| `payum-migrate-gateway` | Port a 1.x gateway package (a `GatewayFactory` with `payum.action.*` actions) to the 2.x gateway, config and handler structure, all at once or one action at a time, keeping backward compatibility. |
| `payum-upgrade-symfony` | Upgrade a Symfony application that uses PayumBundle from Payum 1.x to 2.x: packages, breaking changes, gateway config classes and deprecated controller code. It also reports which of your gateway packages have a 2.x-ready release. |

Each skill does one job. `payum-install-symfony` is for a new integration and stops if your app already uses Payum; upgrading 1.x is `payum-upgrade-symfony`. Neither changes gateway packages. To port a gateway, use `payum-migrate-gateway`. The [repository README](https://github.com/Payum/agent-skills#skills) always has the current list.

## Install the skills

### Any agent: the `skills` CLI

The [`skills` CLI](https://www.npmjs.com/package/skills) works with most agents. It finds the agents installed on your machine and copies the skills into each one's skills folder. It needs Node.js 22.20 or later:

```bash
npx skills add Payum/agent-skills
```

The command asks which skills to install and for which agents. To see the list first, or to install one skill for one agent without prompts:

```bash
npx skills add Payum/agent-skills --list
npx skills add Payum/agent-skills --skill payum-upgrade-symfony -a claude-code
```

The skills go into the current project. Add `-g` to install them for your user, so every project gets them.

### Claude Code

Install the skills as a plugin, so `/plugin` can update them later. Run these two commands inside Claude Code:

```
/plugin marketplace add Payum/agent-skills
/plugin install payum@payum
```

### Gemini CLI

Install the skills as a Gemini CLI extension:

```bash
gemini extensions install https://github.com/Payum/agent-skills
```

Run `gemini extensions update payum` later to pick up new and changed skills.

### Codex, Cursor, GitHub Copilot, OpenCode, Windsurf and others

Use the `skills` CLI. To install a skill by hand, copy its folder into your project's `.agents/skills/` directory, which most agents read:

```bash
git clone https://github.com/Payum/agent-skills
cp -r agent-skills/skills/payum-migrate-gateway your-project/.agents/skills/
```

Claude Code reads `.claude/skills/` instead, so copy the folder there if you install by hand for Claude Code.

### Claude.ai, Claude Desktop and ChatGPT

These apps take a skill as a zip file. Download the zip for the skill you want from the [latest release](https://github.com/Payum/agent-skills/releases/latest), then upload it from the Skills section of the app's settings. Each skill has its own zip, so upload one per skill.

## Use a skill

You do not need to name the skill. Describe the task and the agent picks the matching skill from its description:

```
Add card payments to this Symfony app.
```

```
Upgrade this Symfony app to Payum 2.
```

```
Here are the Paystack API docs: https://paystack.com/docs/api/. Build a Payum gateway for it.
```

```
Port the capture action in src/Acme/Gateway to Payum 2.
```

Agents that support slash commands, such as Claude Code, also let you call a skill by name, for example `/payum-upgrade-symfony`.

The skills fetch pages from payum.dev and, for `payum-create-gateway`, the provider's own docs. Give the agent network access while it runs one.

{% hint style="warning" %}
A skill runs with your permissions and can change your code and run Composer. Read its `SKILL.md` and any scripts it ships before you install it, and review the changes before you deploy them, as you would a pull request from a colleague.
{% endhint %}

## Related pages

To add Payum to a Symfony app by hand, follow [Get started with Symfony](../symfony/get-it-started.md). Upgrading by hand follows the same steps the skills take. [Upgrade from 1.x](../upgrading.md) covers applications, and [Migrate a gateway from 1.x](../gateways/migrating-from-v1.md) covers gateway packages. To understand the code `payum-create-gateway` writes, start with [Gateways](../gateways/README.md).

## Advanced: contribute a skill

Read [CLAUDE.md](https://github.com/Payum/agent-skills/blob/main/CLAUDE.md) in the skills repository before you add or change a skill. It lists what every skill needs. The repository's script creates and checks a skill:

```bash
python3 scripts/skills.py new <name> "<what it does and when to use it>"
python3 scripts/skills.py validate
```

Write the instructions in `skills/<name>/SKILL.md` between the two commands, then open a pull request.
