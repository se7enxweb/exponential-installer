{* installer/admin: statistics, security and abuse of install.exponential.earth. Shared components only (a4-card,
   a4-table, a4-toolbar, a4-filterbar, a4-badge, a4-meter, a4-bars with a4-pct-N); module classes in
   stylesheets/modules/installer.css; no inline CSS. Every chart has its numbers in a table. *}
<div class="context-block a4-page a4-installer">

<div class="box-header"><div class="box-ml">
<h1 class="context-title">{'Exponential Installer'|i18n( 'design/admin/installer' )}</h1>
<div class="header-mainline"></div>
</div></div>

<div class="box-ml"><div class="box-mr"><div class="box-content">

<nav class="a4-toolbar a4-installer-tabs" aria-label="{'Sections'|i18n( 'design/admin/installer' )|wash}">
{foreach $tabs as $t}<a class="a4-btn{if eq( $t, $tab )} is-active{/if}" href={concat( 'expinstaller/admin/', $t )|ezurl}{if eq( $t, $tab )} aria-current="page"{/if}>{$t|upfirst|wash}</a>{/foreach}
</nav>

<p class="a4-installer-status">
{if $public}<span class="a4-badge is-ok">{'Public'|i18n( 'design/admin/installer' )}</span>{else}<span class="a4-badge is-warn">{'Not launched: anonymous requests get 404'|i18n( 'design/admin/installer' )}</span>{/if}
<span class="a4-installer-period">{$data.from|wash} &ndash; {$data.to|wash}</span>
{if $notice}<span class="a4-badge is-info">{$notice|wash}</span>{/if}
</p>

<form class="a4-filterbar" method="get" action={concat( 'expinstaller/admin/', $tab )|ezurl}>
    <label for="ins-from">{'From'|i18n( 'design/admin/installer' )}</label> <input id="ins-from" type="date" name="from" value="{$data.from|wash}" />
    <label for="ins-to">{'To'|i18n( 'design/admin/installer' )}</label> <input id="ins-to" type="date" name="to" value="{$data.to|wash}" />
    <input class="button" type="submit" value="{'Show'|i18n( 'design/admin/installer' )|wash}" />
</form>

{if eq( $tab, 'overview' )}
<section class="a4-card a4-installer-section">
<h2>{'Funnel'|i18n( 'design/admin/installer' )}</h2>
<p class="a4-installer-note">{'Script, manifest and launcher downloads come from the server; started and successful installs only from opt-in reports.'|i18n( 'design/admin/installer' )}</p>
<table class="a4-table a4-installer-bars"><thead><tr><th scope="col">{'Stage'|i18n( 'design/admin/installer' )}</th><th scope="col">{'Share'|i18n( 'design/admin/installer' )}</th><th scope="col">{'Hits'|i18n( 'design/admin/installer' )}</th><th scope="col">{'Unique sources'|i18n( 'design/admin/installer' )}</th></tr></thead><tbody>
{foreach $data.funnel as $r}<tr><th scope="row">{$r.key|wash}</th><td><span class="a4-meter a4-pct-{$r.pct}"><span></span></span></td><td>{$r.hits}</td><td>{$r.uniques}</td></tr>{/foreach}
</tbody></table>
</section>

<section class="a4-card a4-installer-section">
<h2>{'installer.sh downloads per day'|i18n( 'design/admin/installer' )}</h2>
<div class="a4-bars a4-installer-days" role="img" aria-label="{'Downloads per day; the numbers are in the table below'|i18n( 'design/admin/installer' )|wash}">{foreach $data.downloads as $d}<span class="a4-pct-{$d.pct}" title="{$d.day|wash}: {$d.hits}"></span>{/foreach}</div>
<details><summary>{'Numbers'|i18n( 'design/admin/installer' )}</summary>
<table class="a4-table"><tbody>{foreach $data.downloads as $d}<tr><th scope="row">{$d.day|wash}</th><td>{$d.hits}</td></tr>{/foreach}</tbody></table>
</details>
</section>

<div class="a4-installer-grid">
{foreach array( hash( 'title', 'Installer versions', 'rows', $data.versions ), hash( 'title', 'Operating systems', 'rows', $data.os ), hash( 'title', 'Countries', 'rows', $data.countries ), hash( 'title', 'Time to first byte (ms)', 'rows', $data.ttfb ) ) as $chart}
<section class="a4-card a4-installer-section">
<h2>{$chart.title|i18n( 'design/admin/installer' )}</h2>
<table class="a4-table a4-installer-bars"><tbody>
{foreach $chart.rows as $r}<tr><th scope="row">{if $r.key}{$r.key|wash}{else}&ndash;{/if}</th><td><span class="a4-meter a4-pct-{$r.pct}"><span></span></span></td><td>{$r.hits}</td></tr>{/foreach}
</tbody></table>
</section>
{/foreach}
</div>
{/if}

{if eq( $tab, 'failures' )}
<section class="a4-card a4-installer-section">
<h2>{'Reports by recipe'|i18n( 'design/admin/installer' )}</h2>
<table class="a4-table a4-installer-bars"><tbody>
{foreach $data.outcomes as $r}<tr><th scope="row">{$r.key|wash}</th><td><span class="a4-meter a4-pct-{$r.pct}"><span></span></span></td><td>{$r.hits}</td></tr>{/foreach}
</tbody></table>
</section>
<section class="a4-card a4-installer-section">
<h2>{'Failures: recipe, OS, error class, step'|i18n( 'design/admin/installer' )}</h2>
<table class="a4-table a4-installer-bars"><thead><tr><th scope="col">{'Recipe'|i18n( 'design/admin/installer' )}</th><th scope="col">OS</th><th scope="col">{'Error class'|i18n( 'design/admin/installer' )}</th><th scope="col">{'Step'|i18n( 'design/admin/installer' )}</th><th scope="col"></th><th scope="col">{'Count'|i18n( 'design/admin/installer' )}</th></tr></thead><tbody>
{foreach $data.errors as $r}<tr><td>{$r.recipe|wash}</td><td>{$r.os|wash}</td><td><code>{$r.error_class|wash}</code></td><td>{$r.step|wash}</td><td><span class="a4-meter is-bad a4-pct-{$r.pct}"><span></span></span></td><td>{$r.hits}</td></tr>
{foreachelse}<tr><td colspan="6">{'No failures reported in this period.'|i18n( 'design/admin/installer' )}</td></tr>{/foreach}
</tbody></table>
</section>
{/if}

{if eq( $tab, 'security' )}
<section class="a4-card a4-installer-section">
<h2>{'Security events per day'|i18n( 'design/admin/installer' )}</h2>
<div class="a4-bars a4-installer-days" role="img" aria-label="{'Security events per day'|i18n( 'design/admin/installer' )|wash}">{foreach $data.timeline as $d}<span class="a4-pct-{$d.pct}" title="{$d.day|wash}: {$d.hits}"></span>{/foreach}</div>
<table class="a4-table a4-installer-bars"><tbody>
{foreach $data.types as $r}<tr><th scope="row">{$r.key|wash}</th><td><span class="a4-meter is-warn a4-pct-{$r.pct}"><span></span></span></td><td>{$r.hits}</td></tr>{/foreach}
</tbody></table>
</section>
<section class="a4-card a4-installer-section">
<h2>{'Latest events'|i18n( 'design/admin/installer' )}</h2>
<table class="a4-table"><thead><tr><th scope="col">{'Time (UTC)'|i18n( 'design/admin/installer' )}</th><th scope="col">{'Type'|i18n( 'design/admin/installer' )}</th><th scope="col">{'Severity'|i18n( 'design/admin/installer' )}</th><th scope="col">ASN</th><th scope="col">{'Country'|i18n( 'design/admin/installer' )}</th><th scope="col">{'Detail'|i18n( 'design/admin/installer' )}</th></tr></thead><tbody>
{foreach $data.events as $e}<tr><td>{$e.created|datetime( 'custom', '%Y-%m-%d %H:%i' )}</td><td>{$e.type|wash}</td><td><span class="a4-badge{if eq( $e.severity, 'high' )} is-bad{elseif eq( $e.severity, 'medium' )} is-warn{/if}">{$e.severity|wash}</span></td><td>{$e.asn}</td><td>{$e.country|wash}</td><td>{foreach $e.detail as $k => $v}<code>{$k|wash}={$v|wash}</code> {/foreach}</td></tr>
{foreachelse}<tr><td colspan="6">{'No security events.'|i18n( 'design/admin/installer' )}</td></tr>{/foreach}
</tbody></table>
</section>
{/if}

{if eq( $tab, 'abuse' )}
<section class="a4-card a4-installer-section">
<h2>{'Blocked or throttled sources'|i18n( 'design/admin/installer' )}</h2>
<p class="a4-installer-note">{'Sources are salted hashes (never IPs) or ASNs. A block answers 429 with Retry-After until it expires.'|i18n( 'design/admin/installer' )}</p>
<table class="a4-table"><thead><tr><th scope="col">{'Kind'|i18n( 'design/admin/installer' )}</th><th scope="col">{'Source'|i18n( 'design/admin/installer' )}</th><th scope="col">{'Reason'|i18n( 'design/admin/installer' )}</th><th scope="col">{'Expires (UTC)'|i18n( 'design/admin/installer' )}</th><th scope="col">{'Hits'|i18n( 'design/admin/installer' )}</th><th scope="col"></th></tr></thead><tbody>
{foreach $data.blocks as $b}<tr><td>{$b.source_kind|wash}</td><td><code>{$b.source|shorten( 16 )|wash}</code></td><td>{$b.reason|wash}</td><td>{$b.expires|datetime( 'custom', '%Y-%m-%d %H:%i' )}</td><td>{$b.hits}</td>
<td><form method="post" action={'expinstaller/admin/abuse'|ezurl}><input type="hidden" name="LiftBlockID" value="{$b.id}" /><input class="button" type="submit" value="{'Lift'|i18n( 'design/admin/installer' )|wash}" /></form></td></tr>
{foreachelse}<tr><td colspan="6">{'No blocks.'|i18n( 'design/admin/installer' )}</td></tr>{/foreach}
</tbody></table>
</section>
<section class="a4-card a4-installer-section">
<h2>{'Busiest networks, last 24 hours'|i18n( 'design/admin/installer' )}</h2>
<table class="a4-table a4-installer-bars"><thead><tr><th scope="col">ASN</th><th scope="col">{'Country'|i18n( 'design/admin/installer' )}</th><th scope="col"></th><th scope="col">{'Requests'|i18n( 'design/admin/installer' )}</th><th scope="col">{'Sources'|i18n( 'design/admin/installer' )}</th></tr></thead><tbody>
{foreach $data.sources as $s}<tr><td>{$s.asn}</td><td>{$s.country|wash}</td><td><span class="a4-meter a4-pct-{$s.pct}"><span></span></span></td><td>{$s.hits}</td><td>{$s.sources}</td></tr>{/foreach}
</tbody></table>
<p class="a4-installer-note">{'Limits'|i18n( 'design/admin/installer' )}: {foreach $data.limits as $k => $v}<code>{$k|wash}={$v}</code> {/foreach}</p>
</section>
{/if}

{if eq( $tab, 'mirrors' )}
<section class="a4-card a4-installer-section">
<h2>{'Mirror probes'|i18n( 'design/admin/installer' )}</h2>
<table class="a4-table"><thead><tr><th scope="col">{'Mirror'|i18n( 'design/admin/installer' )}</th><th scope="col">{'Status'|i18n( 'design/admin/installer' )}</th><th scope="col">ms</th><th scope="col">{'Manifest sha256'|i18n( 'design/admin/installer' )}</th><th scope="col">{'Time (UTC)'|i18n( 'design/admin/installer' )}</th></tr></thead><tbody>
{foreach $data.mirrors as $m}<tr><td>{$m.mirror|wash}</td><td><span class="a4-badge{if eq( $m.status, 200 )} is-ok{else} is-bad{/if}">{$m.status}</span></td><td>{$m.ms}</td><td><code>{$m.sha256|shorten( 20 )|wash}</code></td><td>{$m.created|datetime( 'custom', '%Y-%m-%d %H:%i' )}</td></tr>
{foreachelse}<tr><td colspan="5">{'No probes yet.'|i18n( 'design/admin/installer' )}</td></tr>{/foreach}
</tbody></table>
</section>
{/if}

{if eq( $tab, 'retention' )}
<section class="a4-card a4-installer-section">
<h2>{'Retention'|i18n( 'design/admin/installer' )}</h2>
<p class="a4-installer-note">{'Raw rows and the daily salts are deleted after %days days ([Stats] RetentionDays); aggregates stay.'|i18n( 'design/admin/installer',, hash( '%days', $data.retention_days ) )}</p>
<table class="a4-table"><thead><tr><th scope="col">{'Table'|i18n( 'design/admin/installer' )}</th><th scope="col">{'Rows'|i18n( 'design/admin/installer' )}</th><th scope="col">{'Oldest day'|i18n( 'design/admin/installer' )}</th></tr></thead><tbody>
{foreach $data.counts as $c}<tr><td><code>{$c.table|wash}</code></td><td>{$c.rows}</td><td>{$c.first|wash}</td></tr>{/foreach}
</tbody></table>
<form class="a4-toolbar" method="post" action={'expinstaller/admin/retention'|ezurl}>
<input class="button" type="submit" name="RunRetention" value="{'Apply the retention now'|i18n( 'design/admin/installer' )|wash}" />
<input class="button" type="submit" name="Aggregate" value="{'Aggregate today now'|i18n( 'design/admin/installer' )|wash}" />
</form>
</section>
{/if}

{if eq( $tab, 'export' )}
<section class="a4-card a4-installer-section">
<h2>{'Export'|i18n( 'design/admin/installer' )}</h2>
<table class="a4-table"><tbody>
{foreach $data.metrics as $m}<tr><th scope="row"><code>{$m|wash}</code></th>
<td><a href={concat( 'expinstaller/admin/export/(from)/', $data.from, '/(to)/', $data.to, '/(format)/csv?metric=', $m )|ezurl}>CSV</a></td>
<td><a href={concat( 'expinstaller/admin/export/(from)/', $data.from, '/(to)/', $data.to, '/(format)/json?metric=', $m )|ezurl}>JSON</a></td></tr>{/foreach}
</tbody></table>
</section>
{/if}

</div></div></div>
</div>
