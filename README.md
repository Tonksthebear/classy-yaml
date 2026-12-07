# Classy::Yaml
This was created to provide convenient utility class grouping for environments without a bundler (or any situation where you might not want to add custom css classes). 

## Usage
After installing the gem, the helper method `yass` will be available from anywhere. It looks for the definitions in the YAML file `config/utility_classes.yml` (note: you must add this yourself).

## Installation

Add this line to your application's Gemfile:

```ruby
gem "classy-yaml"
```

And then execute:
```bash
$ bundle install
```

Or install it yourself as:
```bash
$ gem install classy-yaml
```

## Usage

### Default Settings

You can override any of the following settings in an initializer such as `config/initializers/classy_yaml.rb`:

```ruby
Classy::Yaml.setup do |config|
  config.default_file = "config/utility_classes.yml"
  config.extra_files = []
  config.override_tag_helpers = false  # Process all ERB tag helper class: attribute through `yass` when it is a non-string
end
```

### YAML Configuration

Create your utility classes YAML file (`config/utility_classes.yml`):

```yaml
btn:
  base: "px-4 py-2 rounded font-medium" # Base class is automatically applied when referencing a sibling of base
  primary: "bg-blue-500 text-white hover:bg-blue-600"
  secondary: "bg-gray-200 text-gray-800 hover:bg-gray-300"
  danger: "bg-red-500 text-white hover:bg-red-600"

card:
  compact: "m-4"
```

You can also define classes as YAML arrays

```yaml
btn:
  base: "px-4 py-2 rounded font-medium" # Base class is automatically applied when referencing a sibling of base
  primary: "bg-blue-500 text-white hover:bg-blue-600"
  secondary: "bg-gray-200 text-gray-800 hover:bg-gray-300"
  danger: "bg-red-500 text-white hover:bg-red-600"
  warning: # Hideous example
    - "bg-yellow-200"
    - "text-gray-100"
```

> [!WARNING]
> If using tailwind, be sure to point the tailwind configuration to your yaml files for parsing 

### Using the Helper

In your views or components:

```erb
<!-- Basic usage -->
<button class="<%= yass(btn: :primary) %>">
  Click me
</button>

<!-- <button class="px-4 py-2 rounded font-medium bg-blue-500 text-white hover:bg-blue-600">Click me</button> -->

<!-- Multiple classes -->
<button class="<%= yass(btn: :primary, card: :compact) %>">
  Button in card
</button>

<!-- <button class="px-4 py-2 rounded font-medium bg-blue-500 text-white hover:bg-blue-600 m-4">Click me</button> -->

<!-- Skip base classes -->
<button class="<%= yass(btn: :primary, skip_base: true) %>">
  Button without base
</button>

<!-- <button class="bg-blue-500 text-white hover:bg-blue-600">Click me</button> -->

<!-- With config.override_tag_helpers = true -->
<%= tag.div class: { btn: :primary, card: :compact } do %>
  Automatic class processing
<% end %>

<div class="px-4 py-2 rounded font-medium bg-blue-500 text-white hover:bg-blue-600 m-4"></div>
```

The helper reads argument hashes and arrays without changing them. You can reuse frozen arguments across calls. The `add` option also works when no YAML file exists.

Classy YAML checks component files, extra files, the default file, and engine files in that priority order. Base classes and specific classes fall back independently. Control options such as `skip_base` and `classy_files` are not YAML lookup keys.

### ViewComponent Integration

Include the component helpers in your ViewComponent:

```ruby
class ExampleComponent < ViewComponent::Base
  include Classy::Yaml::ComponentHelpers
end
```

This will automatically look for a sidecar file `example_component.yml` file alongside your component. For example:

```yaml
# config/utility_classes.yml
btn:
  base: "px-3 py-2"
  blue: "text-blue-200 bg-blue-500"
  yellow: "text-yellow-200 bg-blue-500"
  
  
# app/components/example_component/example_component.yml
btn:
  purple: "text-purple-200 bg-blue-500"


# app/components/example_component/example_component.html.erb

<button class="<%= yass(btn: :purple) %>">Classy Button</button>

# <button class="px-3 py-2 text-purple-200 bg-blue-500">Click me</button> 
```

## Tailwind Merge Integration

Classy YAML detects if [tailwind_merge](https://github.com/gjtorikian/tailwind_merge) is installed and will leverage it when fetching classes with `yass`. Please read their documentation for installation and benefits.


## Caching and development reloads

Classy YAML needs no configuration for its caches. The railtie chooses their behavior from `Rails.application.config.cache_classes`.

- **Results.** `yass` remembers the result for each set of arguments (including `add:`, `skip_base:` and `classy_files:`) in a bounded least-recently-used cache of `Classy::Yaml.cache_size` entries (5,000 by default). A repeated call does no YAML lookup and no class merge. A call that logs an invalid key warning is not cached, so the warning appears on every call. Set `Classy::Yaml.cache_size = 0` to turn the result cache off.
- **YAML files.** Each file is parsed once and compiled to frozen lookup data. A missing or invalid file is also remembered.
- **Classes cached (test, production).** Classy YAML never checks the files again. Edits take effect after a restart or `Classy::Yaml.setup`. At boot, Classy YAML parses the default, engine, and extra files and builds the `tailwind_merge` merger, so forked workers (Puma `preload_app!`, parallel tests) share them.
- **Classes reloaded (development).** At the start of each request or job (the Rails executor), Classy YAML marks its files for a check. The next `yass` call checks each YAML file it has read once, including missing component files. An edit, addition, deletion, or replacement takes effect on the next request. Outside the executor, for example in a console, call `reload!`.

`Classy::Yaml.setup` and the file setters clear all caches. When `tailwind_merge` is available, Classy YAML reuses one merger per process in all environments. A lock protects the merger cache during concurrent calls.

## Configuration Options

| Option | Default | Description |
|--------|---------|-------------|
| `default_file` | `"config/utility_classes.yml"` | Path to the main YAML file |
| `extra_files` | `[]` | Array of additional YAML files (above default and engine files; below component files) |
| `engine_files` | `[]` | Array of engine YAML files (lowest priority) |
| `override_tag_helpers` | `false` | Automatically process class symbols/hashes in Rails tag helpers |
| `cache_size` | `5000` | Maximum number of cached `yass` results; `0` turns the result cache off |

## PHP

Classy for PHP is a framework-free port: `new Classy(basePath: ..., engineFiles: [...], defaultFile: ..., extraFiles: [...])` and `$classy->yass(['btn' => 'primary'])`.

### Installation

The package is not on Packagist. Add this repository to the `repositories` of your app's `composer.json`:

```json
{
    "repositories": [
        { "type": "vcs", "url": "https://github.com/Tonksthebear/classy-yaml" }
    ]
}
```

Then install it. Composer takes the version from the git tag (`v1.8.0` and later):

```bash
composer require tonksthebear/classy-yaml:^1.8
```

### Compiled layers

Without a compiled file, each PHP-FPM request parses and compiles the static YAML layers (engine, default and extra files) again. Compile them once, for example at deploy time, into a PHP file that returns plain arrays. Opcache keeps that array in shared memory.

```php
use Tonksthebear\ClassyYaml\Classy;

// Deploy step: takes the same layer arguments as the constructor. Writes atomically.
Classy::compileLayers(
    $app.'/bootstrap/cache/classy_layers.php',
    basePath: $app,
    engineFiles: [$vendor.'/ui-kit/classes.yml'],
    defaultFile: 'config/utility_classes.yml',
    extraFiles: ['config/forms.yml'],
);

// Each request or worker: reads no static YAML file and does not stat the sources.
$classy = Classy::fromCompiledLayers(
    $app.'/bootstrap/cache/classy_layers.php',
    basePath: $app, // resolves relative classy_files paths
    reloading: false,
    cacheSize: 5000,
    tailwindMerge: true,
);
```

- Component files (`classy_files:` arguments) still load at runtime. With `reloading: true`, `filesMayHaveChanged()` reloads an edited component file and keeps the compiled layers.
- `resetCaches()` keeps the compiled layers.
- The compiled file records the signature (mtime, ctime, size, inode, device) of each source file, or `null` for a missing file. It also records the layer arguments of the compile (the base path, and the engine, default and extra files resolved against it). In development, pass the same layer arguments to `compiledLayersAreStale()` and recompile when it returns true:

```php
$layers = [
    'basePath' => $app,
    'engineFiles' => [$vendor.'/ui-kit/classes.yml'],
    'defaultFile' => 'config/utility_classes.yml',
    'extraFiles' => ['config/forms.yml'],
];
if (Classy::compiledLayersAreStale($compiledFile, ...$layers)) {
    Classy::compileLayers($compiledFile, ...$layers);
}
```

`compiledLayersAreStale()` returns true when:

- a source file was edited, deleted or created after the compile,
- a layer argument differs from the compile (another default file, a `null` default file, extra or engine files added, removed or in another order, or another base path),
- the compiled file is missing, unreadable, of another format version, or has invalid metadata.

The layer arguments take the same names and defaults as `compileLayers()`. Without `basePath`, the base path recorded at the compile resolves relative paths. With only `$compiledFile`, `compiledLayersAreStale()` checks the source signatures only and ignores changed layer arguments. Production code does not call it.

`Classy::fromCompiledLayers()` throws `Tonksthebear\ClassyYaml\CompiledLayersUnavailable`, which extends `\RuntimeException`, when the compiled file is missing, unreadable, of another format version, or has invalid metadata. A file of an earlier format version (for example from an earlier release) is stale: compile it again. `compileLayers()` throws a plain `\RuntimeException` when it cannot write the file.

### TailwindMerge setup cost

`tales-from-a-dev/tailwind-merge-php` already ships a precompiled default class map and builds its default merger once per process. Its constructor accepts a PSR-16 `CacheInterface`, but that cache stores merge results, not the merger's configuration, so it does not remove the setup cost of the first merger in a process. Classy for PHP therefore passes no cache. With `tailwindMerge: true`, `warm()` builds the merger ahead of the first request in a long-running worker.

## Contributing

Bug reports and pull requests are welcome on GitHub at https://github.com/Tonksthebear/classy-yaml. This project is intended to be a safe, welcoming space for collaboration, and contributors are expected to adhere to the [code of conduct](CODE_OF_CONDUCT.md).

## License

The gem is available as open source under the terms of the [MIT License](https://opensource.org/licenses/MIT).

## Code of Conduct

Everyone interacting in the Classy::Yaml project's codebases, issue trackers, chat rooms and mailing lists is expected to follow the [code of conduct](CODE_OF_CONDUCT.md).
