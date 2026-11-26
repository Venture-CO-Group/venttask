import { readFileSync, readdirSync, statSync } from 'node:fs'
import { join, relative } from 'node:path'
import { describe, expect, it } from 'vitest'
import { parse as parseSfc } from '@vue/compiler-sfc'
import { NodeTypes, baseParse, type ElementNode, type TemplateChildNode } from '@vue/compiler-core'

/** Attributes that reach the user as text; they must be bound to t(), never literal. */
const TEXT_ATTRIBUTES = ['title', 'placeholder', 'alt', 'aria-label', 'aria-description', 'label', 'hint', 'error']

function vueFiles(dir: string): string[] {
  return readdirSync(dir).flatMap((name) => {
    const path = join(dir, name)
    if (statSync(path).isDirectory()) return vueFiles(path)
    return path.endsWith('.vue') ? [path] : []
  })
}

function literals(children: TemplateChildNode[], found: string[] = []): string[] {
  for (const node of children) {
    if (node.type === NodeTypes.TEXT && /\p{L}/u.test(node.content)) found.push(`text "${node.content.trim()}"`)
    if (node.type === NodeTypes.ELEMENT) {
      const element = node as ElementNode
      for (const prop of element.props) {
        if (prop.type === NodeTypes.ATTRIBUTE && TEXT_ATTRIBUTES.includes(prop.name) && prop.value && /\p{L}/u.test(prop.value.content)) {
          found.push(`${prop.name}="${prop.value.content}"`)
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
})
