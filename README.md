# Stromnetz: Live / German Grid: Live

This repository is a German fork of [National Grid: Live](https://grid.iamkate.com/) ([KateMorley/grid](https://github.com/KateMorley/grid)), a project by [Kate Morley](https://iamkate.com/). Same architecture and visual design, adapted to show the live status of **Germany's** electric power grid instead of Great Britain's: generation mix, price, carbon intensity and grid frequency, updated every fifteen minutes. The site is bilingual, with German at `/` and English at `/en/`.

Live at [netz.vterskov.de](https://netz.vterskov.de/), rebuilt from the API every five minutes.

## Development

The development environment uses [Docker](https://www.docker.com/).

Copy `.env.example` to `.env` and edit the values as appropriate. At a minimum, `DATABASE_PASSWORD` must be given a value.

To start the containers:

```
docker compose up --detach
```

Once the containers are running, you can view the site at [http://localhost:9714/](http://localhost:9714/). Port 9714 was chosen by the original author due to its slight resemblance to the word 'grid'.

To run the update script:

```
docker compose exec php php /var/grid/update.php
```

To stop the containers:

```
docker compose down
```

## Production

The production environment does not use Docker, instead running directly on the server. PHP 8.3 or later and a recent version of MariaDB or MySQL are required. The live deployment runs PHP 8.5, and the development image is pinned to the same version so that a deprecation in a newer PHP surfaces locally rather than in production, which is how `curl_close()` being removed in 8.5 was found.

### Files

Copy `.env.example` to `.env` and edit the values as appropriate. At a minimum, `DATABASE_PASSWORD` must be given a value.`DATABASE_HOSTNAME` should be changed to `localhost` if the database is running on the same server.

Upload `.env`, `update.php`, and the `classes` and `public` directories to the server.

### Database

Create a database and a user with `SELECT`, `INSERT`, `UPDATE`, and `DELETE` privileges, and import `grid.sql` into the database.

### Web server

Configure the server to serve the contents of the `public` directory, with directory-index resolution enabled so that `/en/` serves `public/en/index.html`. This directory contains only static files, so the web server does not need to support PHP.

The live deployment runs nginx from [nginx.org's own repository](https://nginx.org/en/linux_packages.html#Ubuntu), with its configuration in `/etc/nginx/conf.d/netz-live.conf`. Two details there are worth keeping if you rewrite it: cache lifetimes are chosen with a `map` rather than an `add_header` inside each `location`, because an `add_header` in a location replaces the ones set on the server and would silently drop the security headers from those responses; and the HTML is served `no-cache`, since the update script rewrites it every five minutes and the page polls for a newer copy.

### Cron

Set up a cron job to execute the `update.php` script (using the [PHP CLI SAPI](https://www.php.net/manual/en/features.commandline.usage.php)) every five minutes. The cron job must run as a user with write access to `public/favicon.svg`, `public/index.html`, and `public/en/index.html`.

The script outputs details of the update process to standard output, and details of errors to standard error. An error with an individual data source does not abort the rest of the update process.

[frequency.php](frequency.php) gathers the grid frequency and needs a cron job of its own, every minute, as the same user: each run takes six readings ten seconds apart into `/var/lib/netz-live/`, and prints a line only when one fails. Without it, or without `NETZFREQUENZMESSUNG_NR`, the frequency comes from Energy-Charts, with Gridradar behind it where `GRIDRADAR_TOKEN` is set.

### Monitoring

`update.php` reports the failures it can see, but its worst one is invisible to it. SMARD once left a single generation series unpublished for eighteen hours; every run completed cleanly and logged nothing but `OK`, because a run that has nothing valid to write is not an error. The site simply stopped moving. Counting errors cannot catch that — only the age of the newest quarter hour can.

[watchdog.php](watchdog.php) is run from its own cron job, every thirty minutes, and reports when the data stops advancing for more than two hours, when the database is unreachable, and when there is no data at all. It remembers what it last reported, so a long outage alerts once rather than every half hour, and forgets once the problem clears, so a recurrence is reported immediately. It also touches `/var/lib/netz-live/watchdog.ok` on every clean check — a watchdog that speaks only when something is wrong otherwise looks identical whether all is well or it stopped running months ago.

Alerts go to Telegram if `ALERT_TELEGRAM_TOKEN` and `ALERT_TELEGRAM_CHAT` are set, and to a webhook if `ALERT_WEBHOOK` is, as a JSON `POST` with a `text` field. They are printed regardless, so cron captures them either way. With no channel configured the watchdog still works, but nobody is told — the deployment needs at least one.

### Backups

The eleven years of history can be rebuilt from SMARD in about eight minutes with `backfill.php`, so the dumps exist for what cannot: the accumulated visit counts and the wind records, both of which are only ever built up locally.

The live deployment dumps the database nightly to `/root/backups` via `/usr/local/bin/netz-live-backup`, keeping a week. Note that this protects against the data being corrupted, not against losing the machine; copying the dumps somewhere else is left to whoever runs it.

### Fonts

The site is set in [Proza](https://www.fontspring.com/fonts/bureau-roffa/proza) by Bureau Roffa, Light and Regular, as the upstream project is. These are commercial fonts, so — as upstream's — they are not included in this repository: the licence forbids distributing them with a website's source. Webfont licences can be bought from Fontspring, where Proza Regular is free and Light is not; the site expects them as `public/proza-light.woff2` and `public/proza-regular.woff2`.

Without them the pages fall back to the system's sans serif, as upstream's do. Until November 2026 the site was set in [IBM Plex Sans](https://github.com/IBM/plex) instead, chosen after two failed attempts at a free stand-in for Proza: Proza Libre, its free version, has no weight below 400, so every page read heavier than upstream, whose body text is 300; and Source Sans 3 draws a visibly different question mark, unmistakable once several help icons sit on screen together. Plex fixed both, but it was never Proza, and the difference showed on every page.

### Cloudflare

Visit counts will be retrieved from Cloudflare if the `CLOUDFLARE_API_TOKEN` and `CLOUDFLARE_ZONE_ID` environment variables are set to non-empty strings. The Cloudflare API token must be configured to provide Analytics Read access for the zone.

Cloudflare only protects what cannot be reached around it. The site's own certificate is published in Certificate Transparency logs and internet-wide scanners record which address answers for it, so the origin's address should be assumed public rather than treated as a secret: an audit found the origin serving the full site to a direct request, which bypassed the CDN's caching, rate limiting and DDoS protection entirely.

Two things close that, both regenerated by `/usr/local/bin/netz-live-cloudflare` from the ranges Cloudflare publishes at [cloudflare.com/ips-v4](https://www.cloudflare.com/ips-v4) and `ips-v6`:

- `ufw` admits ports 80 and 443 only from those ranges. SSH stays open to everywhere, since locking it to the CDN would lock everyone out.
- `/etc/nginx/conf.d/zz-cloudflare.conf` restores the visitor's address from `CF-Connecting-IP`, trusting the header only from those same ranges so it cannot be forged, and turns off `server_tokens`.

The same file adds a `default_server` returning 444. Without one the site's own block answers for every name on those ports including the bare address, so anyone could point a domain of theirs at the machine and serve a copy of the site.

Keeping the firewall and the nginx list in one script is deliberate: two hand-maintained copies drift, and drift means either visitors logged as the CDN or real traffic refused outright.

Certificate renewal continues to work through this, which is worth knowing because it looks as though it should not: Let's Encrypt's validators are not Cloudflare addresses, but the record is proxied, so the challenge reaches the edge and is forwarded to the origin like any other request. Verified with `certbot renew --dry-run` after the firewall was narrowed. It does leave renewal depending on the CDN, which a DNS-01 challenge would not.

### Domain and banner

The canonical and `hreflang` URLs come from the `BASE_URL` constant at the top of [UI](classes/UI/UI.php); change it there if the site moves.

The original repository's `public/banner.png` (an Open Graph preview image reading "National Grid: Live") was replaced with `banner-de.png` and `banner-en.png`, drawn in the site's own palette, along with a matching `favicon.png` and `apple-touch-icon.png`.

## Codebase structure

PHP classes can be found in the `classes` directory. The [Database](classes/Database.php) class directly within this directory is responsible for all database access. The other classes are divided into three namespaces:

The [Data](classes/Data) namespace contains classes for reading data from the various data sources, as documented further below.

The [State](classes/State) namespace contains classes representing the data needed to output the user interface. The [State](classes/State/State.php) class is the overall container; an instance of this class is returned by the `getState()` method of a `Database` instance. [Prediction](classes/State/Prediction.php) also lives here, estimating the quarter hours that have happened but have not yet been published.

The [UI](classes/UI) namespace contains classes that output the user interface, including the [I18n](classes/UI/I18n.php) class, which holds the German/English translation strings and locale-aware number/date formatting. The [UI](classes/UI/UI.php) class has overall responsibility for outputting the HTML for a given locale, while the [Favicon](classes/UI/Favicon.php) class outputs the dynamically-updated favicon (shared between locales).

Unlike the original, which ingests data at mismatched 5-minute and 30-minute resolutions and so needs a raw tier that gets aggregated up to a half-hour tier, every German data source below is natively quarter-hourly, so this fork ingests directly into a single `past_quarter_hours` base table, which is then rolled up into `past_days`, `past_weeks`, and `past_years` exactly as in the original.

## Data sources

### [ENTSO-E Transparency Platform](https://transparency.entsoe.eu/)

The platform the European transmission system operators publish to, and where Germany's four — 50Hertz, Amprion, TenneT and TransnetBW — file their figures first. Generation and cross-border flows are read from here by the [Entsoe](classes/Data/Entsoe.php) class, which needs an API token in `ENTSOE_API_TOKEN`.

Reading the first-hand source rather than a republisher takes about half an hour off the age of the newest figure. Two details of the platform decide most of how that class is written:

- **Generation is read for each of the four control areas and summed**, not for the German control area `10Y1001A1001A83F` as a whole, whose figure is only complete once the last operator has reported. The four sum to the whole to the hundredth of a gigawatt. What each last answered is kept in `/var/lib/netz-live/areas.json` by [AreaCache](classes/Data/AreaCache.php), so that one whose request fails is estimated like one that has not reported. The whole country's domain is still the one for most flows, though the Nordic borders and the Dutch one are read against the bidding zone, and the DE-LU bidding zone `10Y1001A1001A82H`, which includes Luxembourg and so overstates the country by a couple of hundred megawatts, the one for the price.
- **Points are curve type A03**, a variable-length block: a point appears only where the value changes and holds until the next one or until the period ends. That is right for a border whose flow has not moved all day, and wrong for wind and solar, where a period declaring one point across hours means the operators have not published yet. Each type is therefore held for at most a few quarter hours past a period's last point before the reading is treated as absent; between two points a value is held for as long as it lasts.

Read from here:

- **Generation** — lignite, hard coal, gas, biomass, solar, wind onshore/offshore, hydro, pumped storage, and the remainders grouped as other renewable and other conventional. Pumped storage consumption is reported separately and stored negated.

  A quarter hour is written once two of the four operators have reported every fast-moving type. What the other two have reported of it is used as it stands, and the rest of their share is estimated until their own figures arrive and replace the estimate: solar and wind from that operator's own day-ahead forecast, gas in step with the other three, pumped storage by its usual share of theirs, and the rest held at its last report. Measured over October and November 2026, that misses an operator's whole share by about 0.5GW an hour on and 1.8GW two days on, in a country generating 50 to 70GW. The page names an estimated operator under the time, and the watchdog reports one silent for more than ninety minutes. From 10 November 2026 Amprion reported nothing for more than two days, and before this the whole site stood still with it.

  Within each operator's figures, the types that must be in are decided by how quickly a source can move rather than how large it is — solar shifts around 928MW between quarter hours where hydro shifts 37 — so a mix missing solar is refused while one missing hydro is not. This is why gaps appear during an upstream outage instead of rows showing a collapse that never happened.
- **Physical cross-border flows** with Germany's eleven interconnected neighbours (Austria, Belgium, Czech Republic, Denmark, France, Luxembourg, Netherlands, Norway, Poland, Sweden, Switzerland).

  Flows are used in preference to the scheduled commercial exchanges. Germany sits inside the Continental European synchronous grid, where power reaches a buyer along whichever lines carry it, so a sale to one neighbour can flow through another: measured over a day the two series agree on the country's overall balance to within a few hundred megawatts, but disagree per neighbour by a gigawatt or more, at times even in direction. Flows are what actually happened.

  They still trail the generation slightly, so they are written separately and the last known figures are carried forward over the quarter hours they don't reach, rather than holding the generation back.
- **Day-ahead forecasts** of solar, both winds and the load, filed by the operators the day before, which the estimate is built on. Energy-Charts republishes the same figures — the two match to a few megawatts — and is read in their place when ENTSO-E cannot be.
- **Day-ahead scheduled exchanges** across the same borders but Luxembourg, which shares the bidding zone, read by [Schedules](classes/Data/Schedules.php) twice an hour and kept beside the forecast. They are never shown as flows — the paragraph above is why — but a border's flow moves with its schedule, which is known the day before, so they are what the estimate divides the transfers between the countries by.

### [SMARD](https://www.smard.de/)

The electricity market data platform of the [Bundesnetzagentur](https://www.bundesnetzagentur.de/), the German federal network regulator, and the **fallback** for generation and flows: when ENTSO-E cannot be reached, or for a single border it has no flow for, [Generation](classes/Data/Generation.php) reads the same figures from here and prints `(SMARD fallback: …)` into the update log.

Being a republisher of ENTSO-E, it can never be fresher — measured over a calm night the two ran neck and neck, ENTSO-E ahead by a quarter hour at most — and during a platform outage both stall together, since they trace to the same submissions. The fallback earns its keep in the extremes rather than the average: on 27 August 2026 SMARD stalled five hours in the morning while ENTSO-E's API timed out through the afternoon, each covering the other.

Each series lives in its own file, one per calendar week, at `chart_data/{id}/DE/{id}_DE_quarterhour_{monday}.json`, where `{monday}` is the millisecond timestamp of midnight German local time on the Monday starting the week. Requests need a browser user agent, and the files carry an `ETag` that conditional requests ignore, so caching gains nothing; the [Smard](classes/Data/Smard.php) class instead fetches the thirty-odd files it needs in parallel. Values are megawatt hours produced within the quarter hour, so multiplying by four gives megawatts.

SMARD is also the source of the **day-ahead auction price** for the DE-LU bidding zone, licensed CC BY 4.0. Settled the day before, so it runs ahead of the generation rather than behind it.

### The historic archive

SMARD's archive reaches back to the start of 2015, and [backfill.php](backfill.php) imports it in one pass — about eight minutes for eleven and a half years. Without it the year and all-time views hold only as much as the site has been running for, and the wind records are whatever the past few weeks happened to produce.

Three things about the archive are worth knowing, since each one is a fact about the grid rather than a gap in the data:

- **Nuclear** ran until 15th April 2023, when Emsland, Isar 2 and Neckarwestheim 2 were disconnected. The column is imported for the years it ran and sits at zero afterwards; the regular update doesn't read the series at all, since SMARD stopped publishing weekly files for it in 2024. Leaving it out would understate the pre-2023 mix by around a tenth.
- **Norway and Belgium** only appear from late 2020, when NordLink and ALEGrO went into service. Earlier quarter hours are zero because there was no interconnector.
- **The price** comes from the joint Germany/Austria/Luxembourg bidding zone until it was split on 1st October 2018, and from DE-LU afterwards. Both series are read for every week and the German one wins where it exists, because neither ends on a Monday and a week straddling the split would otherwise come back empty.

Carbon intensity is imported from Energy-Charts year by year, which reaches back to 2015 as well, so the history carries official figures rather than calculated ones.

### [Energy-Charts](https://www.energy-charts.info/)

Run by the [Fraunhofer Institute for Solar Energy Systems ISE](https://www.ise.fraunhofer.de/). The carbon intensity is read from here, which neither ENTSO-E nor SMARD publishes in a usable form, and three more things in reserve:

- `/co2eq` — carbon intensity of German electricity generation
- `/frequency` — grid frequency, at one-second resolution, when the readings from netzfrequenzmessung.de stop
- `/v2/public_power_forecast` — the day-ahead forecast for solar, wind and demand, when ENTSO-E's cannot be read
- `/price` — the day-ahead price, for any quarter hour up to now that both SMARD and ENTSO-E leave empty

It arrives around three hours after the fact, where the generation it describes is barely an hour old. Rather than show a stale figure beside a current mix, [Emissions](classes/Data/Emissions.php) fills the remaining quarter hours in from the generation mix itself, and the official figure overwrites the calculation as soon as it arrives.

An official figure that disagrees with the one calculated from the same quarter hour's mix by more than 100 g/kWh is discarded as broken and the calculated one kept: the source occasionally emits a value with no relation to the generation it describes — on 29 August 2026 it jumped from 125 to 622 g/kWh while the mix stayed almost pure solar and wind. The check compares against the mix rather than an absolute ceiling, because a legitimate figure does reach 718 on a still, dark evening, and it is stateless, so a corrected figure is taken up on the next run.

The emission factors were calibrated by fitting the official series against the mix over a fortnight, holding the renewables at zero and keeping each factor within the range its technology can plausibly take. The fitted values turn out to be direct combustion emissions rather than lifecycle ones, which is what the official series tracks: lignite at 1074 g/kWh and hard coal at 720 g/kWh sit where the literature puts them. Checked against 105 hours the fit had not seen, the calculation reproduces the official figure to a mean error of 7 g/kWh, with 99% of quarter hours within 20 g/kWh, against values ranging from 111 to 718.

**The forecast** is the day-ahead one for solar, both winds and demand, and exists because the measured mix is always an hour or so behind: a quarter hour must end before the operators can report it. [Prediction](classes/State/Prediction.php) estimates the quarter hours that have happened but have not been published, drawn as a dashed line — inside a band whose width is the error measured for that line at that reach, once the delay passes an hour. Everything is anchored to the last confirmed quarter hour, with the forecast supplying only the *change* since then: solar and wind move by their forecasts, demand by its forecast with weights that shift with the season, coal and gas take three tenths of whatever the demand asks for beyond what solar and wind give, and the transfers take the rest, so demand = generation + transfers holds of every estimated quarter hour. The transfers are divided between the countries by their day-ahead schedules, each followed as far as its flows were measured to follow it, and pumped storage by the price, which it pumps against when power is cheap and generates into when it is dear. The day-ahead forecast rather than the one revised through the day, because the revised one failed in exactly the stalls the estimate exists for, and because the day-ahead one is never rewritten afterwards, so it could be measured over every stored quarter hour rather than guessed at. The estimates are never written to the database, so no confirmed figure can be displaced by one.

### [netzfrequenzmessung.de](https://www.netzfrequenzmessung.de/)

The grid frequency, measured by Dr. Gobmaier GmbH with meters of its own and read with an access number the operator issued to this site for non-commercial use (`NETZFREQUENZMESSUNG_NR`). Energy-Charts was the source until its measurement stopped for four days from 5 November 2026, and is now asked only when these readings stop.

**Grid frequency** is the only measured figure on the page describing now rather than a finished quarter hour — the band under the panel, below the pie chart on a phone, shows demand now, which is estimated, beside the price now, which was set the day before — and the only one never stored in the database: averaging it into the quarter-hourly table would destroy the second-by-second movement that makes it worth showing. The service publishes only the reading of the moment, so [frequency.php](frequency.php) takes one every ten seconds and keeps the past hour on disk for the sparkline, and each update reads that hour back. When the newest reading is more than two minutes old, Energy-Charts is asked for its past hour instead, then Gridradar, with a short-lived on-disk cache standing in for up to fifteen minutes when all three fail. It is also **not German** — the whole Continental European synchronous area turns in step, which is why the page says "Kontinentaleuropa".

### [Gridradar](https://www.gridradar.net/)

The last source for the grid frequency, read with the token of a free account (`GRIDRADAR_TOKEN`): the median of Gridradar's own measurement units across the synchronous area, at one-second resolution, a quarter of an hour behind. Free access cannot ask for a span — each answer carries on from the end of the one before, up to an hour — so [Gridradar](classes/Data/Gridradar.php) keeps the readings on disk and adds each answer to them. Gridradar allows its figures to be shown on condition that the figure itself links to it, not an explanatory page or a tooltip, so the band names gridradar.net whenever it shows Gridradar's reading.

PHP classes: [Entsoe](classes/Data/Entsoe.php), [Smard](classes/Data/Smard.php), [Generation](classes/Data/Generation.php), [Emissions](classes/Data/Emissions.php), [Pricing](classes/Data/Pricing.php), [Forecast](classes/Data/Forecast.php), [Frequency](classes/Data/Frequency.php), [Netzfrequenzmessung](classes/Data/Netzfrequenzmessung.php), [Gridradar](classes/Data/Gridradar.php)

Unlike the UK original, Germany doesn't need a separate "embedded generation" data source: the generation figures already cover the whole country including distributed solar and wind, so there's no `Demand.php` equivalent.

## Future plans

Nuclear power isn't shown, since Germany's last three reactors shut down on 15th April 2023 and the series has reported nothing since. Battery storage isn't shown, for the same double-counting reason described in the original project (and because neither source reports a distinct battery series for Germany).

Following the original project's philosophy: the aim is a limited scope and a concise interface for the general public, not specialised analysis for energy industry experts.
