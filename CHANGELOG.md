# Changelog

## [2.0.3] - 2026-12-31

### Added

- The admin panel and the admin MCP server show the full IP address of a visitor. A search for a full address returns only the lookups of that address.

### Changed

- The privacy page no longer says that the last part of the IP address is hidden from the administrator.
- The Compose file uses MariaDB 11.8 and upgrades an existing local database at the start. The tests cover MariaDB 11.8 and MySQL 9.
- The README describes the themes, the version numbers, the HTTP codes of the API errors and what a proxy must do with cookies.
- `make lint` checks the complexity of every script.

## [2.0.2] - 2026-12-31

### Added

- The site and the admin panel have a dark theme. They follow the theme of the device until the visitor chooses one with the button in the header.
- The ticker is on every page and at every screen width, also in the admin panel. It stops under the pointer or the keyboard focus.
- The admin panel has a footer with the version number.

### Changed

- The button that stopped the ticker and the label beside the logo are gone, also from the cover images of shared links.
- Browsers no longer store the MCP setup page and the privacy page, because a stored copy would show an old theme.
- The privacy page describes the cookie that keeps the chosen theme.
- The description of the MCP tool `whois_lookup` says that it checks if a domain is available.

## [2.0.1] - 2026-12-29

### Fixed

- Long setting names on the settings screen of the admin panel no longer cover the values beside them.

## [2.0.0] - 2026-12-29

### Added

- WHOIS, RDAP and SSL certificate lookup service with Turkish and English pages, a JSON API, two MCP servers and an admin panel.
- The database connection can come from the `MYSQL_*` settings of a hosting platform.
- A shared link shows a large cover image in the language of the page.
- The cover image of a shared result page shows the domain that was looked up. The cover of the home page shows the site where the link was shared.
- The page footer shows the version number, and the MCP servers report the same number.

### Changed

- Browsers that opened the site once use only HTTPS from then on.
- The web server refuses database dumps, logs and editor backups.
- Private files of every folder stay out of the Docker image.
- The image files are smaller and look the same (#1).
- The README describes the current site, the production setup and the move to another domain.
- The project has the MIT license.
- CI starts from the branch `main`.
- The migration test removes its database volumes at the end.
- Git ignores database dumps in the top directory.

### Fixed

- The admin panel opens after a login that started from a link on another site.
- The migration files stay in the image when a builder applies ignore patterns to every folder.
