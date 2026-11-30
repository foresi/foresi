# 52. Modules contribute their API schemas, MCP instructions and languages

* Status: accepted
* Date: 2026-11-29
* Amends: [ADR 0044](0044-public-extension-contract.md) (new public names), [ADR 0027](0027-api-and-mcp.md) (where the response schemas are written)

## Context and problem statement

The core (the `kind=core` modules Shared, Audit, Attachment, Events, Identity, Instance and Party, with Ui) should know nothing of any business module (ADR 0038). Three things still broke that rule:

* **OpenAPI schemas.** `src/Shared/config/packages/nelmio_api_doc.yaml` held all 133 component schemas. 126 of them belong to business modules, so an instance without Invoicing still advertised `InvoiceDetail`, while the paths already followed the installed modules. A module of another vendor could not add a schema at all, so an operation of acme/fleet answered without a described shape.
* **MCP server instructions.** One static string in `mcp.yaml` named invoices, contacts and webhooks. It went stale as modules added write tools, and it did not change with the installed modules.
* **Languages.** The list of languages was `User::LOCALES = ['cs', 'en']` in Identity, with copies in Party and Ui and hard-coded `cs` defaults. A language pack had no way in.

## Decision drivers

* The contract of ADR 0044: public names live in `Contract\` namespaces or in the list of names, never in Nelmio or the MCP SDK, which are internal choices.
* A module of another vendor adds its part without editing the core.
* Only the installed modules show up.
* The schemas stay data, written the way they were.

## Considered options

For the schemas:

* A convention file per module, `config/api/schemas.yaml`, read by one internal describer (chosen). Shopware 6 does the same with `Resources/Schema/` per bundle and one loader.
* A tagged PHP interface returning the schemas: a class per module that only returns its YAML.
* Each module registers a Nelmio describer: Nelmio would become part of the contract.
* Prepending `nelmio_api_doc.documentation.components`: rejected, the node is a variable node, so the last module would overwrite the others.
* Generating schemas from the presenters (API Platform style): rewrites every schema and presenter; still possible later, schema by schema, without changing this contract.

For the MCP instructions:

* A paragraph per module through a tagged interface, composed by a compiler pass (chosen).
* Prepending `mcp.servers.default.instructions`: a scalar, the last one wins.
* One generic text in Shared: loses advice that measurably changed client behaviour, such as searching contacts before creating one.

For the languages:

* Languages contributed through the contract (chosen).
* An instance setting: an operator could enable a language nobody translated.
* Derived from the translation files present: one stray catalogue would offer a language everywhere.

## Decision outcome

### API schemas

Each module brings its schemas in `config/api/schemas.yaml` at its root. The file holds `components.schemas` and nothing else; paths come from the operations and controllers, info and security from Shared. `ModuleSchemasPass` reads the file of every installed module in the kernel's module order, and the internal describer `ModuleSchemas` (priority −440, before `OperationDocs` at −450) adds them to the document.

* Foresi's modules keep their schema names, because API clients generate code from them. A module of another vendor starts each name with its id in StudlyCase, such as `AcmeFleetVehicle`.
* Two modules naming one schema stop the container build with both module ids.
* A schema refers only to its own module's schemas, Shared's and those of the modules it requires. A test checks it; at runtime, a test of each module subset checks that every `$ref` of the document resolves.
* Shared keeps the generic schemas: `Money`, `Address`, `Reference`, `Problem`, `FieldDefinition`, `SavedView` and `ViewList`. The record kinds of `FieldDefinition.record` come from the field registry.
* The `<Record>CustomFields` schemas stay generated from the field registry (ADR 0045).

### MCP instructions

`Foresi\Shared\Contract\Mcp\ServerInstructions` (tag `foresi.shared.mcp_instructions`) gives one paragraph of plain English, at most 400 characters, about the module's tools. Shared gives the generic part. A compiler pass replaces the bundle's static instructions with the composition, Shared first and then the modules in dependency order, so the session and the stateless handshake carry the same text. A module may contribute none.

### Languages

`Foresi\Shared\Contract\Language\Language` (an ISO 639-1 code and its native name), `LanguageSource` (tag `foresi.shared.language`) and the read service `Languages` replace the constant lists. Shared contributes English, the base and fallback, and Czech. The instance's default language is the parameter `foresi.default_language` (default `en`). Codes stay two letters; regional variants wait for a real need.

### Positive consequences

* With only the core installed, the document, the handshake and the screens name no business module.
* A module of another vendor describes its answers, advises MCP clients and adds a language without editing the core.

### Negative consequences

* A file path, `config/api/schemas.yaml`, becomes a public name of the contract.
* Schemas are still written by hand next to the presenters that produce them.

## Links

* [Shopware: BundleSchemaPathCollection](https://github.com/shopware/shopware/blob/trunk/src/Core/Framework/Api/ApiDefinition/Generator/BundleSchemaPathCollection.php)
* [NelmioApiDocBundle configuration](https://github.com/nelmio/NelmioApiDocBundle/blob/master/src/DependencyInjection/Configuration.php)
* [MCP lifecycle: InitializeResult.instructions](https://modelcontextprotocol.io/specification/2025-11-25/basic/lifecycle)
