[CmdletBinding()]
param(
    [string[]]$Modules,
    [switch]$DryRun
)

$ErrorActionPreference = 'Stop'
$utf8 = [System.Text.UTF8Encoding]::new($false, $true)
$template = [IO.File]::ReadAllText((Join-Path $PSScriptRoot 'templates/module-ci.yml'), $utf8).Replace("`r`n", "`n")
$root = Join-Path (Split-Path $PSScriptRoot -Parent) 'modules'
$folders = @(Get-ChildItem -LiteralPath $root -Directory -Force)
if ($PSBoundParameters.ContainsKey('Modules')) {
    foreach ($slug in $Modules) {
        if ($slug -notin $folders.Name) { throw "Unknown module: $slug" }
    }
    $folders = @($folders | Where-Object { $_.Name -in $Modules })
}

foreach ($folder in $folders) {
    $slug = $folder.Name
    if ($folder.LinkType -or $slug -notmatch '^[a-z0-9_-]+$') { throw "Invalid module: $slug" }
    $plugins = @(Get-ChildItem -LiteralPath $folder.FullName -File -Filter '*.php' | Where-Object {
        $header = [IO.File]::ReadAllText($_.FullName)
        $header = $header.Substring(0, [Math]::Min(8192, $header.Length))
        $header -match '(?im)^[ \t/*#]*Plugin Name:[ \t]*\S' -and
        $header -match '(?im)^[ \t/*#]*Version:[ \t]*\S'
    })
    if ($plugins.Count -ne 1) { throw "Expected one main plugin file in $slug, found $($plugins.Count)" }
    $plugin = $plugins[0].Name
    if ($plugin -notmatch '^[a-z0-9_.-]+\.php$') { throw "Invalid plugin filename: $plugin" }
    $content = $template.Replace('__MODULE_SLUG__', $slug).Replace('__PLUGIN_FILE__', $plugin)
    $dir = Join-Path $folder.FullName '.github/workflows'
    $ci = Join-Path $dir 'ci.yml'
    $legacy = Join-Path $dir 'notify-core.yml'
    foreach ($path in @((Split-Path $dir -Parent), $dir, $ci, $legacy)) {
        if ((Test-Path -LiteralPath $path) -and (Get-Item -LiteralPath $path -Force).LinkType) {
            throw "Unexpected link: $path"
        }
    }
    if (![IO.File]::Exists($ci) -or [Convert]::ToBase64String([IO.File]::ReadAllBytes($ci)) -cne [Convert]::ToBase64String($utf8.GetBytes($content))) {
        Write-Output "Write $ci ($plugin)"
        if (!$DryRun) {
            [void][IO.Directory]::CreateDirectory($dir)
            [IO.File]::WriteAllText($ci, $content, $utf8)
        }
    }
    if ([IO.File]::Exists($legacy)) {
        Write-Output "Remove $legacy"
        if (!$DryRun) { Remove-Item -LiteralPath $legacy }
    }
}
