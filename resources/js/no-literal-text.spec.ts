import { readFileSync, readdirSync, statSync } from 'node:fs'
import { join, relative } from 'node:path'
import { describe, expect, it } from 'vitest'
import { parse as parseSfc } from '@vue/compiler-sfc'
import { NodeTypes, baseParse, type DirectiveNode, type ElementNode, type SimpleExpressionNode, type TemplateChildNode } from '@vue/compiler-core'

/** Attributes that reach the user as text; they must be bound to t(), never literal. */
const TEXT_ATTRIBUTES = ['title', 'placeholder', 'alt', 'aria-label', 'aria-description', 'label', 'hint', 'error']

function vueFiles(dir: string): string[] {
  return readdirSync(dir).flatMap((name) => {
    const path = join(dir, name)
    if (statSync(path).isDirectory()) return vueFiles(path)
    return path.endsWith('.vue') ? [path] : []
  })
}

/** A bound expression that is nothing but a quoted string with letters: 'Hello', "Hello", `Hello`. */
function literalExpression(expression: string): string | null {
  const match = expression.trim().match(/^(['"`])([\s\S]*)\1$/)
  if (!match || !/\p{L}/u.test(match[2])) return null
  if (match[1] === '`' && match[2].includes('${')) return null
  return match[2]
}

function literals(children: TemplateChildNode[], found: string[] = []): string[] {
  for (const node of children) {
    if (node.type === NodeTypes.TEXT && /\p{L}/u.test(node.content)) found.push(`text "${node.content.trim()}"`)
    if (node.type === NodeTypes.INTERPOLATION) {
      const literal = literalExpression((node.content as SimpleExpressionNode).content ?? '')
      if (literal !== null) found.push(`{{ "${literal}" }}`)
    }
    if (node.type === NodeTypes.ELEMENT) {
      const element = node as ElementNode
      for (const prop of element.props) {
        if (prop.type === NodeTypes.ATTRIBUTE && TEXT_ATTRIBUTES.includes(prop.name) && prop.value && /\p{L}/u.test(prop.value.content)) {
          found.push(`${prop.name}="${prop.value.content}"`)
        }
        if (prop.type === NodeTypes.DIRECTIVE) {
          const directive = prop as DirectiveNode
          const argument = directive.arg?.type === NodeTypes.SIMPLE_EXPRESSION ? directive.arg.content : ''
          const literal = directive.name === 'bind' && TEXT_ATTRIBUTES.includes(argument)
            ? literalExpression((directive.exp as SimpleExpressionNode | undefined)?.content ?? '')
            : null
          if (literal !== null) found.push(`:${argument}="${literal}"`)
        }
      }
      literals(element.children, found)
    }
  }
  return found
}

const root = join(__dirname)

describe('no literal user-facing text in templates (rule 5)', () => {
  it.each(vueFiles(root).map((file) => [relative(root, file), file]))('%s', (_name, file) => {
    const { descriptor } = parseSfc(readFileSync(file, 'utf8'))
    const template = descriptor.template?.content ?? ''
    expect(literals(baseParse(template).children)).toEqual([])
  })

  it('catches a literal when there is one', () => {
    expect(literals(baseParse('<p>Hello</p><input placeholder="Name" /><span>{{ t("x") }}</span>').children))
      .toEqual(['text "Hello"', 'placeholder="Name"'])
  })

  it('catches literals in bound attributes and interpolations', () => {
    const template = `<VtField :label="'Workspace name'" /><Head :title="\`My Day\`" /><p>{{ 'Hello' }}</p>
      <VtField :label="t('ok')" /><p>{{ \`\${n}\` }}</p><i :aria-label="label" />`
    expect(literals(baseParse(template).children))
      .toEqual([':label="Workspace name"', ':title="My Day"', '{{ "Hello" }}'])
  })
})
