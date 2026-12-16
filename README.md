# Elementor Role-Based Access (Grant-Then-Restrict)

WordPress plugin that gives `Editor` roles full access to Elementor, Theme Builder, HTML widget, and Appearance → Menus while locking core WordPress Settings, Plugins, Users, Tools, Themes, and security/activity-log pages—and restricts `Author` roles to Elementor Form Submissions only.

## Automatic WordPress Updates via GitHub

The plugin checks `main` on GitHub for a newer `Version` header in `elementor-submissions-access.php` and surfaces native update notifications, version details, and one-click upgrades inside the WordPress Plugins dashboard.

To release an update:
1. Bump the `Version:` header in `elementor-submissions-access.php`.
2. Commit and push to `main`.
3. In WordPress (`Dashboard → Updates` → **Check again**, or on the automatic 6-hour check), click **Update now**.
