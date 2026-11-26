# LUMOS Post Image Generator

WordPress plugin that creates a featured image for every post from its title:

- **4K featured image** (3840×2160) and a **1200×630 social share image** (Facebook, LinkedIn, X link previews).
- Random background from your uploaded photos (or a generated pattern).
- Title font size, weight (Unbounded Light → Black), case, alignment, position, margins, line spacing, colour, shadow, accent line.
- Logo and an optional second image (partner logo, QR code) in any corner. SVG, PNG, JPG.
- Settings with live preview under **LUMOS → Post Image Generator**.
- Works with Lumos SEO, Yoast and Rank Math; outputs its own Open Graph tags when no SEO plugin is active.

## How it works

When a post with a title is saved and has no featured image, the plugin generates one and sets it as the featured image.
Changing the title regenerates it. A featured image you choose yourself is never replaced.
The Posts list has a **New cover image** link to re-roll the background.

## Install

Download `lumos-post-cover-vX.Y.Z.zip` from [Releases](https://github.com/centralbaku/LUMOS-Post-Image-Generator/releases)
→ WP Admin → Plugins → Add New → Upload Plugin. Requires PHP 7.4+ with GD.

## Updates

WordPress checks this repository's latest GitHub Release every 6 hours and shows the normal
**"Update available"** notice under Plugins; click **Update now**. To check immediately:
Dashboard → Updates → **Check again**.

### Publishing an update (from your Mac)

```bash
# 1. make and commit your changes
git add -A && git commit -m "Describe the change"
# 2. release: bumps version, updates CHANGELOG, tags and pushes
scripts/release.sh 1.2.0 "Describe the change"
```

GitHub Actions lints the code, checks the tag matches the plugin version, builds
`lumos-post-cover-v1.2.0.zip` and attaches it to the release. Sites pick it up on their next check.

The plugin folder on sites is `lumos-post-cover`; keep that name so updates replace the right folder.
